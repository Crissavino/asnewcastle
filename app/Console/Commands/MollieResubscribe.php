<?php

namespace App\Console\Commands;

use App\Models\Member;
use App\Services\Mollie\MollieGateway;
use Illuminate\Console\Command;

/**
 * Reprograma el débito automático de UN jugador: cancela la suscripción
 * vigente y crea una nueva con el primer cobro en {start}, reusando el
 * mandato. Nació para el dueño (el pago del alta contaba como septiembre, así
 * que el recurrente tenía que arrancar en octubre) y sirve igual para
 * cualquiera que haya pagado por adelantado un mes que no se jugó: se le
 * corre el primer cobro y esa plata le cubre el mes que viene.
 *
 *   php artisan mollie:resubscribe {start=YYYY-MM-DD} {modo}
 *   php artisan mollie:resubscribe 2027-03-01 go --jugador=Schiopu
 *   Sin --jugador va el dueño (OWNER_PHONE). modo=go ejecuta; si no, simulacro.
 */
class MollieResubscribe extends Command
{
    protected $signature = 'mollie:resubscribe {start} {modo=dry} {--jugador= : parte del nombre; sin esto, el dueño}';

    protected $description = 'Cancela y recrea la suscripción de un jugador con nuevo inicio';

    public function handle(MollieGateway $mollie): int
    {
        $nombre = $this->option('jugador');

        if ($nombre) {
            $members = Member::withoutGlobalScopes()->with(['user', 'club'])
                ->whereHas('user', fn ($q) => $q->where('name', 'like', '%'.$nombre.'%'))
                ->get();

            // Mismo recaudo que app:cuota-efectivo: si el nombre no identifica a
            // uno solo, no se adivina — se reprograma el débito de otro.
            if ($members->count() !== 1) {
                $this->error("El nombre no identifica a un solo jugador ({$members->count()} coincidencias):");
                $members->each(fn ($m) => $this->line("  #{$m->id} {$m->user?->name}"));

                return self::FAILURE;
            }

            $member = $members->first();
        } else {
            $member = Member::withoutGlobalScopes()->with(['user', 'club'])
                ->whereHas('user', fn ($q) => $q->where('phone', config('app.owner_phone')))
                ->first();
        }

        if (! $member) {
            $this->error($nombre ? 'jugador no encontrado' : 'dueño (OWNER_PHONE) no encontrado');

            return self::FAILURE;
        }

        $start = $this->argument('start');
        $go = $this->argument('modo') === 'go';

        $this->info("jugador #{$member->id} {$member->user?->name}");
        $this->line("  cust={$member->mollie_customer_id} sub actual={$member->mollie_subscription_id} status={$member->subscription_status}");
        $this->line("  monto suscripto={$member->subscribedFeeCents()} cents · nuevo inicio={$start}");

        if (! $go) {
            $this->warn('SIMULACRO. Pasá "go" para cancelar y recrear.');

            return self::SUCCESS;
        }

        $mollie->resubscribe($member->fresh(['user', 'club']), route('webhooks.mollie'), $start);

        $member->refresh();
        $this->info("LISTO. sub nueva={$member->mollie_subscription_id} status={$member->subscription_status} (primer cobro {$start})");

        return self::SUCCESS;
    }
}
