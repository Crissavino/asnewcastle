<?php

use App\Models\AuditLog;
use App\Models\Due;
use App\Models\Member;
use App\Models\Payment;

function cuotaPausa(Member $member, string $period, string $status = 'pending', int $cents = 30000): Due
{
    return Due::create([
        'club_id' => $member->club_id,
        'member_id' => $member->id,
        'period' => $period,
        'amount_cents' => $cents,
        'status' => $status,
        'due_date' => $period,
    ]);
}

it('condona las cuotas pendientes del mes pausado y no toca los otros meses', function () {
    $manager = Member::factory()->manager()->create();
    $jugador = Member::factory()->for($manager->club)->create();

    $noviembre = cuotaPausa($jugador, '2026-11-01');
    $diciembre = cuotaPausa($jugador, '2026-12-01');

    $this->artisan('app:pausar-mes', ['periodo' => '2026-12', 'modo' => 'go', '--solo' => 'cuotas'])
        ->assertSuccessful();

    expect($diciembre->fresh()->status)->toBe('waived')
        ->and($noviembre->fresh()->status)->toBe('pending');

    expect(AuditLog::withoutGlobalScopes()
        ->where('action', 'due.status.set')
        ->where('subject_id', $diciembre->id)
        ->count())->toBe(1);
});

it('el simulacro no cambia nada', function () {
    $manager = Member::factory()->manager()->create();
    $jugador = Member::factory()->for($manager->club)->create();

    $diciembre = cuotaPausa($jugador, '2026-12-01');

    $this->artisan('app:pausar-mes', ['periodo' => '2026-12', '--solo' => 'cuotas'])
        ->assertSuccessful();

    expect($diciembre->fresh()->status)->toBe('pending')
        ->and(AuditLog::withoutGlobalScopes()->where('action', 'due.status.set')->count())->toBe(0);
});

it('no toca una cuota del mes que ya tiene pago online', function () {
    $manager = Member::factory()->manager()->create();
    $jugador = Member::factory()->for($manager->club)->create();

    $diciembre = cuotaPausa($jugador, '2026-12-01');
    Payment::create([
        'due_id' => $diciembre->id,
        'provider' => 'mollie',
        'mollie_payment_id' => 'tr_pausa_1',
        'amount_cents' => 30000,
        'application_fee_cents' => 0,
        'status' => 'succeeded',
        'paid_at' => now(),
    ]);

    $this->artisan('app:pausar-mes', ['periodo' => '2026-12', 'modo' => 'go', '--solo' => 'cuotas'])
        ->assertSuccessful();

    expect($diciembre->fresh()->status)->toBe('pending');
});

it('deja en paz las cuotas ya pagadas o condonadas del mes', function () {
    $manager = Member::factory()->manager()->create();
    $jugador = Member::factory()->for($manager->club)->create();

    $pagada = cuotaPausa($jugador, '2026-12-01', 'paid');

    $this->artisan('app:pausar-mes', ['periodo' => '2026-12', 'modo' => 'go', '--solo' => 'cuotas'])
        ->assertSuccessful();

    expect($pagada->fresh()->status)->toBe('paid');
});
