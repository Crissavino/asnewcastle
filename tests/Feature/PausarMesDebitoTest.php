<?php

use App\Models\Member;
use App\Services\Mollie\MollieGateway;

/**
 * La mitad "débito" de app:pausar-mes. Lo que se prueba acá es la lección de
 * diciembre 2026: la pausa miraba `members.subscription_status` y por eso dejó
 * afuera a tres suscripciones que en Mollie seguían vivas y cobrando el 1° —
 * una de ellas de alguien que ya se había ido del club. Quien manda es Mollie.
 */

/** Gateway falso: contesta lo que le digan y anota qué le pidieron hacer. */
function debitoFake(array $porSub): object
{
    $fake = new class($porSub) extends MollieGateway
    {
        /** @var array<int, string> ids de miembros reprogramados */
        public array $reprogramados = [];

        /** @var array<int, string> fechas de inicio pedidas */
        public array $inicios = [];

        /** @var array<int, int> ids de miembros cancelados */
        public array $cancelados = [];

        public function __construct(private array $porSub) {}

        public function subscriptionInfo(Member $member): ?array
        {
            $info = $this->porSub[$member->mollie_subscription_id] ?? null;

            if ($info === 'red_caida') {
                throw new RuntimeException('connection timed out');
            }

            return $info;
        }

        public function resubscribe(Member $member, string $webhookUrl, string $startDate): void
        {
            $this->reprogramados[] = $member->id;
            $this->inicios[] = $startDate;
            $member->update(['mollie_subscription_id' => 'sub_nueva', 'subscription_status' => 'active']);
        }

        public function cancelSubscription(Member $member): void
        {
            $this->cancelados[] = $member->id;
        }
    };

    app()->instance(MollieGateway::class, $fake);

    return $fake;
}

/** Un jugador con débito, con el estado local que se quiera (da igual: manda Mollie). */
function conDebito(string $sub, string $estadoLocal = 'active', ?string $seFue = null): Member
{
    return Member::factory()->create([
        'mollie_customer_id' => 'cst_'.$sub,
        'mollie_subscription_id' => $sub,
        'subscription_status' => $estadoLocal,
        'fee_type' => 'custom',
        'custom_fee_cents' => 28000,
        'left_at' => $seFue,
    ]);
}

it('corre el cobro de una suscripción past_due que en Mollie sigue viva', function () {
    $jugador = conDebito('sub_viva', 'past_due');
    $fake = debitoFake(['sub_viva' => ['status' => 'active', 'next' => '2027-01-01']]);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', 'modo' => 'go', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->reprogramados)->toBe([$jugador->id])
        ->and($fake->inicios)->toBe(['2027-02-01'])
        ->and($fake->cancelados)->toBeEmpty();
});

it('cancela la suscripción de quien ya se fue del club en vez de reprogramarla', function () {
    $exJugador = conDebito('sub_exjugador', 'past_due', '2026-10-21 10:40:03');
    $fake = debitoFake(['sub_exjugador' => ['status' => 'active', 'next' => '2027-01-01']]);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', 'modo' => 'go', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->cancelados)->toBe([$exJugador->id])
        ->and($fake->reprogramados)->toBeEmpty()
        ->and($exJugador->fresh()->subscription_status)->toBe('canceled');
});

it('no toca al que ya cobra después del mes pausado', function () {
    // Horia: pagó por adelantado, su primer cobro quedó en marzo a propósito.
    conDebito('sub_marzo');
    $fake = debitoFake(['sub_marzo' => ['status' => 'active', 'next' => '2027-03-01']]);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', 'modo' => 'go', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->reprogramados)->toBeEmpty()
        ->and($fake->cancelados)->toBeEmpty();
});

it('no toca al que ya quedó en el mes de destino: correrlo dos veces no cambia nada', function () {
    conDebito('sub_ok');
    $fake = debitoFake(['sub_ok' => ['status' => 'active', 'next' => '2027-02-01']]);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', 'modo' => 'go', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->reprogramados)->toBeEmpty();
});

it('deja en paz una suscripción que Mollie ya no cobra', function () {
    conDebito('sub_cancelada', 'active');
    $fake = debitoFake(['sub_cancelada' => ['status' => 'canceled', 'next' => null]]);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', 'modo' => 'go', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->reprogramados)->toBeEmpty()
        ->and($fake->cancelados)->toBeEmpty();
});

it('reprograma la que está pending sin fecha de cobro', function () {
    $jugador = conDebito('sub_pending', 'past_due');
    $fake = debitoFake(['sub_pending' => ['status' => 'pending', 'next' => null]]);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', 'modo' => 'go', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->reprogramados)->toBe([$jugador->id]);
});

it('si no se puede consultar a Mollie no toca nada: cobrar de menos se arregla, cobrar de más no', function () {
    conDebito('sub_dudosa');
    $fake = debitoFake(['sub_dudosa' => 'red_caida']);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', 'modo' => 'go', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->reprogramados)->toBeEmpty()
        ->and($fake->cancelados)->toBeEmpty();
});

it('el simulacro no toca ninguna suscripción', function () {
    conDebito('sub_dry', 'past_due');
    $fake = debitoFake(['sub_dry' => ['status' => 'active', 'next' => '2027-01-01']]);

    $this->artisan('app:pausar-mes', ['periodo' => '2027-01', '--solo' => 'debito'])
        ->assertSuccessful();

    expect($fake->reprogramados)->toBeEmpty()
        ->and($fake->cancelados)->toBeEmpty();
});
