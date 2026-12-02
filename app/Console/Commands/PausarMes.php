<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Due;
use App\Models\Member;
use App\Services\CuotaLedger;
use App\Services\Mollie\MollieGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pausa la cuota de un mes en el que el club no juega. Hace las dos mitades
 * que hay que frenar, porque la plata entra por dos caminos distintos:
 *
 *  1. Las cuotas ya generadas de ese período pasan a `waived` (condonadas).
 *     Solo las que están `pending` y sin pago: una cobrada no se toca.
 *     Si el mes todavía no llegó, las deja creadas condonadas de antemano:
 *     `cuotas:generar` usa firstOrCreate, así que el 1° las encuentra, no
 *     crea nada y —esto es lo que importa— no manda el aviso de cuota nueva.
 *  2. El débito automático de Mollie se corre un mes: se cancela la
 *     suscripción y se recrea con el primer cobro el 1° del mes siguiente,
 *     reusando el mandato. Si no, Mollie cobra igual aunque no haya cuota.
 *     A quién alcanza eso lo dice MOLLIE, no nuestro `subscription_status`
 *     (ver debito()), y al que ya se fue del club se le cancela en vez de
 *     reprogramarle un cobro que no corresponde.
 *
 *   php artisan app:pausar-mes 2026-12        (dry: no cambia nada)
 *   php artisan app:pausar-mes 2026-12 go     (aplica)
 */
class PausarMes extends Command
{
    protected $signature = 'app:pausar-mes {periodo} {modo=dry} {--solo=ambos : cuotas | debito | ambos}';

    protected $description = 'Condona las cuotas de un mes sin actividad y corre el débito automático un mes (dry por defecto)';

    public function handle(MollieGateway $mollie): int
    {
        $periodo = Carbon::parse($this->argument('periodo'))->startOfMonth();
        $siguiente = $periodo->copy()->addMonthNoOverflow()->startOfMonth();
        $go = $this->argument('modo') === 'go';
        $solo = $this->option('solo');

        if (! in_array($solo, ['cuotas', 'debito', 'ambos'], true)) {
            $this->error('--solo tiene que ser: cuotas, debito o ambos.');

            return self::FAILURE;
        }

        $this->info("PAUSAR {$periodo->format('Y-m')} · próximo cobro {$siguiente->toDateString()}");
        $this->newLine();

        if ($solo !== 'debito') {
            $this->cuotas($periodo, $go);
        }

        if ($solo !== 'cuotas') {
            $this->debito($mollie, $siguiente, $go);
        }

        if (! $go) {
            $this->newLine();
            $this->warn('SIMULACRO: no se cambió nada. Correr con "go" para aplicar.');
        }

        return self::SUCCESS;
    }

    /** Condona las cuotas pendientes del período. */
    protected function cuotas(Carbon $periodo, bool $go): void
    {
        // Mes que todavía no llegó: dejarlas creadas condonadas es lo que evita
        // que el 1° a las 06:00 se generen y les llegue el push de cuota nueva.
        if ($periodo->greaterThan(now()->startOfMonth())) {
            $this->preCondonar($periodo, $go);
            $this->newLine();
        }

        $dues = Due::withoutGlobalScopes()
            ->with(['member.user'])
            ->whereDate('period', $periodo)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        $this->info("CUOTAS pendientes de {$periodo->format('Y-m')}: {$dues->count()}");

        if ($dues->isEmpty()) {
            $this->line('  (nada que condonar)');

            return;
        }

        $total = 0;

        foreach ($dues as $due) {
            // Una cobrada online no se toca a mano: su plata ya entró por el payout.
            if ($due->payments()->exists()) {
                $this->warn("  due #{$due->id} {$due->member?->user?->name}: tiene pago online, NO se toca.");

                continue;
            }

            $total += $due->amount_cents;
            $this->line(sprintf('  due #%d %-34s %s lei → waived', $due->id, $due->member?->user?->name ?? '—', number_format($due->amount_cents / 100, 2)));

            if (! $go) {
                continue;
            }

            DB::transaction(function () use ($due, $periodo) {
                $fresh = Due::withoutGlobalScopes()->whereKey($due->id)->lockForUpdate()->firstOrFail();

                // Se vuelve a mirar bajo lock: entre el dry y el go puede haber
                // entrado el webhook de Mollie y haberla dejado paga.
                if ($fresh->status !== 'pending' || $fresh->payments()->exists()) {
                    return;
                }

                $from = $fresh->status;
                $fresh->update(['status' => 'waived']);

                app(CuotaLedger::class)->sync($fresh, null, $this->managerId($fresh));

                AuditLog::withoutGlobalScopes()->create([
                    'club_id' => $fresh->club_id,
                    'actor_member_id' => $this->managerId($fresh),
                    'action' => 'due.status.set',
                    'subject_type' => $fresh->getMorphClass(),
                    'subject_id' => $fresh->getKey(),
                    'meta' => [
                        'from' => $from,
                        'to' => 'waived',
                        'amount_cents' => $fresh->amount_cents,
                        'nota' => "mes sin actividad: en {$periodo->format('Y-m')} no se juega",
                        'via' => 'consola',
                    ],
                ]);
            });
        }

        $this->line('  TOTAL condonado: '.number_format($total / 100, 2).' lei');
    }

    /**
     * Deja creadas, ya condonadas, las cuotas de un mes que todavía no se
     * generó. La lista de a quién le tocaba sale de Club::membersConCuota(),
     * la misma que usa cuotas:generar.
     */
    protected function preCondonar(Carbon $periodo, bool $go): void
    {
        $this->info("MES FUTURO {$periodo->format('Y-m')}: se deja condonado de antemano");

        $nuevas = 0;

        Club::query()->where('monthly_fee_cents', '>', 0)->each(function (Club $club) use ($periodo, $go, &$nuevas) {
            foreach ($club->membersConCuota()->load('user') as $member) {
                $yaTiene = Due::withoutGlobalScopes()
                    ->where('club_id', $club->id)
                    ->where('member_id', $member->id)
                    ->whereDate('period', $periodo)
                    ->exists();

                if ($yaTiene) {
                    continue;
                }

                $amount = (int) $member->monthlyFeeCents();
                $nuevas++;
                $this->line(sprintf('  %-34s %s lei → waived', $member->user?->name ?? '—', number_format($amount / 100, 2)));

                if (! $go) {
                    continue;
                }

                $due = Due::withoutGlobalScopes()->create([
                    'club_id' => $club->id,
                    'member_id' => $member->id,
                    'period' => $periodo,
                    'amount_cents' => $amount,
                    'status' => 'waived',
                    'due_date' => $periodo->copy()->day(10)->toDateString(),
                ]);

                AuditLog::withoutGlobalScopes()->create([
                    'club_id' => $club->id,
                    'actor_member_id' => $this->managerId($due),
                    'action' => 'due.status.set',
                    'subject_type' => $due->getMorphClass(),
                    'subject_id' => $due->getKey(),
                    'meta' => [
                        'from' => null,
                        'to' => 'waived',
                        'amount_cents' => $amount,
                        'nota' => "mes sin actividad: en {$periodo->format('Y-m')} no se juega",
                        'via' => 'consola',
                    ],
                ]);
            }
        });

        $this->line("  cuotas dejadas condonadas: {$nuevas}");
    }

    /**
     * Corre el primer cobro del débito automático al mes siguiente.
     *
     * Se recorre a TODO el que tenga una suscripción guardada, sea cual sea su
     * `subscription_status`, y se le pregunta a Mollie si esa suscripción sigue
     * cobrando. Filtrar por `subscription_status = 'active'` dejaba afuera a los
     * `past_due` —gente a la que le falló un cobro suelto— cuya suscripción en
     * Mollie seguía viva y cobrando el 1°. Pasó de verdad: la pausa de enero no
     * tocó a tres jugadores, uno de ellos ya fuera del club.
     *
     * Con lo que contesta Mollie se decide:
     *   - no cobra más (cancelada, suspendida, inexistente) → no se toca;
     *   - el jugador se fue del club → se cancela, no hay por qué cobrarle;
     *   - el próximo cobro ya cae en $siguiente o después → ya está bien;
     *   - cobra antes de $siguiente → se reprograma.
     */
    protected function debito(MollieGateway $mollie, Carbon $siguiente, bool $go): void
    {
        $this->newLine();

        $members = Member::withoutGlobalScopes()
            ->with(['user', 'club'])
            ->whereNotNull('mollie_subscription_id')
            ->orderBy('id')
            ->get();

        $this->info("SUSCRIPCIONES guardadas: {$members->count()} (se le pregunta a Mollie por cada una)");

        if ($members->isEmpty()) {
            $this->line('  (nadie con débito)');

            return;
        }

        foreach ($members as $member) {
            $nombre = $member->user?->name ?? '—';

            try {
                $info = $mollie->subscriptionInfo($member);
            } catch (\Throwable $e) {
                $this->error("  #{$member->id} {$nombre}: NO SE PUDO CONSULTAR ({$e->getMessage()}). Queda sin tocar.");

                continue;
            }

            if (! MollieGateway::estadoCobra($info['status'] ?? null)) {
                $this->line(sprintf('  #%d %-34s %s → ya no cobra, se deja', $member->id, $nombre, $info['status'] ?? 'no existe'));

                continue;
            }

            // El que se fue del club no tiene por qué seguir pagando la cuota.
            if ($member->left_at !== null) {
                $this->warn(sprintf('  #%d %-34s SE FUE del club (%s) → se CANCELA', $member->id, $nombre, $member->left_at->toDateString()));

                if ($go) {
                    $this->aplicar(fn () => $this->cancelar($mollie, $member), 'cancelada');
                }

                continue;
            }

            $proximo = $info['next'] ?? null;

            if ($proximo !== null && ! Carbon::parse($proximo)->lessThan($siguiente)) {
                $this->line(sprintf('  #%d %-34s ya cobra el %s → se deja', $member->id, $nombre, $proximo));

                continue;
            }

            $this->line(sprintf(
                '  #%d %-34s cobra el %s · %s lei → se corre a %s',
                $member->id,
                $nombre,
                $proximo ?? 'sin fecha',
                number_format(((int) $member->subscribedFeeCents()) / 100, 2),
                $siguiente->toDateString(),
            ));

            if ($go) {
                $this->aplicar(
                    fn () => $mollie->resubscribe($member->fresh(['user', 'club']), route('webhooks.mollie'), $siguiente->toDateString()),
                    'reprogramada',
                    $member,
                );
            }
        }
    }

    /** Cancela el débito de alguien que ya no está en el club. */
    protected function cancelar(MollieGateway $mollie, Member $member): void
    {
        $mollie->cancelSubscription($member);
        $member->update(['subscription_status' => 'canceled']);
    }

    /** Corre el cambio en Mollie sin que una falla suelta corte el recorrido. */
    protected function aplicar(callable $accion, string $que, ?Member $member = null): void
    {
        try {
            $accion();
            $member?->refresh();
            $this->info("    ok · {$que}".($member ? " · sub nueva={$member->mollie_subscription_id}" : ''));
        } catch (\Throwable $e) {
            $this->error("    FALLÓ: {$e->getMessage()}");
        }
    }

    /** El manager más viejo del club, para firmar el asiento y la auditoría. */
    protected function managerId(Due $due): ?int
    {
        return Member::withoutGlobalScopes()
            ->where('club_id', $due->club_id)
            ->where('role', 'manager')
            ->orderBy('id')
            ->value('id');
    }
}
