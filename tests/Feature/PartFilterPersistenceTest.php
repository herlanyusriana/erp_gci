<?php

use App\Models\Part;
use App\Models\PartType;
use App\Models\Uom;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

it('preserves Part Master search, type, and page filters across edit, create, and back links', function (): void {
    $admin = User::query()->where('email', 'admin@geumcheon.local')->firstOrFail();
    $fgType = PartType::query()->where('code', 'FG')->firstOrFail();
    $uom = Uom::query()->where('is_active', true)->firstOrFail();

    $part = Part::create([
        'part_number' => 'PT-FILTER-'.strtoupper(uniqid()),
        'part_name' => 'BACK PLATE TEST',
        'part_type_id' => $fgType->id,
        'model' => 'MDL-TEST',
        'uom_id' => $uom->id,
        'is_active' => true,
    ]);

    $expectedBackUrl = route('parts.index', [
        'search' => 'BACK',
        'type' => 'FG',
        'page' => '2',
    ]);

    $this->actingAs($admin)
        ->get('/parts?search=BACK&type=FG&page=2')
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('parts.create', ['type' => 'FG']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Master/Part/Form')
            ->where('backUrl', $expectedBackUrl));

    $this->actingAs($admin)
        ->get(route('parts.edit', $part))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Master/Part/Form')
            ->where('backUrl', $expectedBackUrl));

    $this->actingAs($admin)
        ->put(route('parts.update', $part), [
            'part_number' => $part->part_number,
            'part_name' => 'BACK PLATE UPDATED',
            'part_type_id' => $fgType->id,
            'model' => 'MDL-TEST',
            'uom_id' => $uom->id,
            'is_active' => true,
        ])
        ->assertRedirect($expectedBackUrl);
});
