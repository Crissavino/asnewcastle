<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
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
 *  2. El débito automático de Mollie se corre un mes: se cancela la
 *     suscripción y se recrea con el primer cobro el 1° del mes siguiente,
 *     reusando el mandato. Si no, Mollie cobra igual aunque no haya cuota.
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

    /** Corre el primer cobro del débito automático al mes siguiente. */
    protected function debito(MollieGateway $mollie, Carbon $siguiente, bool $go): void
    {
        $this->newLine();

        $members = Member::withoutGlobalScopes()
            ->with(['user', 'club'])
            ->where('subscription_status', 'active')
            ->whereNotNull('mollie_subscription_id')
            ->orderBy('id')
            ->get();

        $this->info("DÉBITO AUTOMÁTICO activo: {$members->count()}");

        if ($members->isEmpty()) {
            $this->line('  (nadie con débito activo)');

            return;
        }

        foreach ($members as $member) {
            $this->line(sprintf(
                '  #%d %-34s sub=%s · %s lei → primer cobro %s',
                $member->id,
                $member->user?->name ?? '—',
                $member->mollie_subscription_id,
                number_format(((int) $member->subscribedFeeCents()) / 100, 2),
                $siguiente->toDateString(),
            ));

            if (! $go) {
                continue;
            }

            try {
                $mollie->resubscribe($member->fresh(['user', 'club']), route('webhooks.mollie'), $siguiente->toDateString());
                $member->refresh();
                $this->info("    ok · sub nueva={$member->mollie_subscription_id}");
            } catch (\Throwable $e) {
                $this->error("    FALLÓ: {$e->getMessage()}");
            }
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
