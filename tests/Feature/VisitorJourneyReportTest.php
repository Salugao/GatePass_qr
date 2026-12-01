<?php

use App\Models\AccessEvent;
use App\Models\GateAlert;
use App\Models\Office;
use App\Models\OfficeAccessLog;
use App\Models\User;
use App\Models\VisitorRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('shows filtered gate, office, and complete visitor journey reports to administrators', function () {
    $this->travelTo(now()->setTime(8, 0));
    $administrator = User::factory()->create(['role' => 'administrator']);
    $security = User::factory()->create(['role' => 'security', 'name' => 'Gate Guard']);
    $officePersonnel = User::factory()->create(['role' => 'office', 'name' => 'Office Handler']);
    $office = Office::query()->where('code', 'ALUMNI')->firstOrFail();
    $otherOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Journey Visitor',
        'contact_number' => '09170000001',
        'id_type' => 'government',
        'id_number' => 'VIS-1001',
        'purpose' => 'Collect alumni records',
        'destination' => $office->name,
        'destination_office_id' => $office->id,
        'visit_date' => today(),
        'status' => 'completed',
        'gate_status' => 'exited',
        'office_status' => 'done',
        'office_arrived_at' => now()->setTime(8, 20),
        'office_completed_at' => now()->setTime(8, 45),
        'reviewed_by' => $security->id,
        'reviewed_at' => now()->setTime(8, 5),
    ]);

    foreach ([['entry', '08:10:00'], ['exit', '08:55:00']] as [$direction, $time]) {
        AccessEvent::query()->create([
            'visitor_registration_id' => $registration->id,
            'actor_id' => $security->id,
            'credential_type' => 'gate_pass',
            'zone' => 'campus',
            'direction' => $direction,
            'location' => 'Main Gate',
            'result' => 'allowed',
            'scanned_at' => today()->setTimeFromTimeString($time),
            'scan_uuid' => (string) Str::uuid(),
        ]);
    }

    foreach ([['entry', '08:20:00'], ['completion', '08:45:00']] as [$direction, $time]) {
        OfficeAccessLog::query()->create([
            'member_id' => null,
            'visitor_registration_id' => $registration->id,
            'office_id' => $office->id,
            'actor_id' => $officePersonnel->id,
            'accessed_at' => today()->setTimeFromTimeString($time),
            'result' => 'allowed',
            'direction' => $direction,
            'flags' => [],
        ]);
    }

    foreach ([
        ['visitor_pass_approved', '08:12:00'],
        ['visitor_office_arrived', '08:21:00'],
        ['visitor_ready_to_exit', '08:46:00'],
    ] as [$type, $time]) {
        $alert = GateAlert::query()->create([
            'type' => $type,
            'priority' => 'normal',
            'message' => 'Visitor workflow notification',
            'metadata' => ['visitor_registration_id' => $registration->id],
            'created_by' => $security->id,
        ]);
        $alert->forceFill(['created_at' => today()->setTimeFromTimeString($time)])->saveQuietly();
    }

    VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Other Office Visitor',
        'contact_number' => '09170000002',
        'id_type' => 'government',
        'id_number' => 'VIS-2002',
        'purpose' => 'Meet the dean',
        'destination' => $otherOffice->name,
        'destination_office_id' => $otherOffice->id,
        'visit_date' => today(),
        'status' => 'approved',
    ]);

    $this->actingAs($administrator)
        ->get(route('reports.index', [
            'report_type' => 'visitor_journey',
            'office_id' => $office->id,
            'status' => 'completed',
            'security_personnel_id' => $security->id,
            'office_personnel_id' => $officePersonnel->id,
        ]))
        ->assertOk()
        ->assertSee('Gate reports')
        ->assertSee('Office reports')
        ->assertSee('Visitor journey')
        ->assertSee('Journey Visitor')
        ->assertSee('08:10:00')
        ->assertSee('08:12:00')
        ->assertSee('08:20:00')
        ->assertSee('08:21:00')
        ->assertSee('08:45:00')
        ->assertSee('08:46:00')
        ->assertSee('08:55:00')
        ->assertSee('Gate Guard')
        ->assertSee('Office Handler')
        ->assertDontSee('Other Office Visitor');

    $this->actingAs($administrator)
        ->get(route('reports.index', ['report_type' => 'gate_report', 'office_id' => $office->id]))
        ->assertOk()
        ->assertSee('Main Gate')
        ->assertSee('Gate Guard')
        ->assertDontSee('Other Office Visitor');

    $this->actingAs($administrator)
        ->get(route('reports.index', ['report_type' => 'office_report', 'office_id' => $office->id]))
        ->assertOk()
        ->assertSee('Alumni Office')
        ->assertSee('Office Handler')
        ->assertDontSee('Other Office Visitor');

    $export = $this->actingAs($administrator)
        ->post(route('reports.export'), [
            'report_type' => 'visitor_journey',
            'format' => 'csv',
            'from' => today()->toDateString(),
            'to' => today()->toDateString(),
            'office_id' => $office->id,
            'status' => 'completed',
            'security_personnel_id' => $security->id,
            'office_personnel_id' => $officePersonnel->id,
        ])
        ->assertOk();

    expect($export->streamedContent())
        ->toContain('Journey Visitor')
        ->toContain('Gate Guard')
        ->toContain('Office Handler')
        ->toContain('08:12:00')
        ->toContain('08:46:00')
        ->toContain('"Total records",1');

    $excelExport = $this->actingAs($administrator)
        ->post(route('reports.export'), [
            'report_type' => 'visitor_journey',
            'format' => 'xls',
            'from' => today()->toDateString(),
            'to' => today()->toDateString(),
            'office_id' => $office->id,
            'status' => 'completed',
            'security_personnel_id' => $security->id,
            'office_personnel_id' => $officePersonnel->id,
        ])
        ->assertOk();

    expect($excelExport->headers->get('content-type'))
        ->toContain('application/vnd.ms-excel')
        ->and($excelExport->streamedContent())
        ->toContain('<?mso-application progid="Excel.Sheet"?>')
        ->toContain('Journey Visitor')
        ->toContain('08:12:00')
        ->toContain('08:46:00')
        ->toContain('Total records')
        ->toContain('</Workbook>');
});

it('does not allow security users to open administrator visitor reports', function () {
    $security = User::factory()->create(['role' => 'security']);

    $this->actingAs($security)
        ->get(route('reports.index', ['report_type' => 'visitor_journey']))
        ->assertForbidden();
});

it('applies visitor summary filters consistently to web and mobile report previews', function (): void {
    $this->travelTo('2026-11-28 10:00:00');
    $administrator = User::factory()->create(['role' => 'administrator']);
    $security = User::factory()->create(['role' => 'security', 'name' => 'Summary Gate Guard']);
    $officePersonnel = User::factory()->create(['role' => 'office', 'name' => 'Summary Office Handler']);
    $office = Office::query()->where('code', 'ALUMNI')->firstOrFail();
    $otherOffice = Office::query()->where('code', 'DEAN')->firstOrFail();
    $registration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Filtered Summary Visitor',
        'contact_number' => '09170000003',
        'id_type' => 'government',
        'id_number' => 'SUMMARY-1003',
        'purpose' => 'Collect alumni records',
        'destination' => $office->name,
        'destination_office_id' => $office->id,
        'visit_date' => today(),
        'status' => 'completed',
    ]);
    $otherRegistration = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Unfiltered Summary Visitor',
        'contact_number' => '09170000004',
        'id_type' => 'government',
        'id_number' => 'SUMMARY-1004',
        'purpose' => 'Meet the dean',
        'destination' => $otherOffice->name,
        'destination_office_id' => $otherOffice->id,
        'visit_date' => today(),
        'status' => 'approved',
    ]);

    AccessEvent::query()->create([
        'visitor_registration_id' => $registration->id,
        'actor_id' => $security->id,
        'credential_type' => 'gate_pass',
        'zone' => 'campus',
        'direction' => 'entry',
        'location' => 'Main Gate',
        'result' => 'allowed',
        'scanned_at' => now(),
        'scan_uuid' => (string) Str::uuid(),
    ]);
    OfficeAccessLog::query()->create([
        'member_id' => null,
        'visitor_registration_id' => $registration->id,
        'office_id' => $office->id,
        'actor_id' => $officePersonnel->id,
        'accessed_at' => now(),
        'result' => 'allowed',
        'direction' => 'entry',
        'flags' => [],
    ]);

    $filters = [
        'report_type' => 'visitor_summary',
        'visitor' => 'Filtered Summary Visitor',
        'office_id' => $office->id,
        'status' => 'completed',
        'security_personnel_id' => $security->id,
        'office_personnel_id' => $officePersonnel->id,
    ];

    $this->actingAs($administrator)
        ->get(route('reports.index', $filters))
        ->assertOk()
        ->assertSee('Filtered Summary Visitor')
        ->assertDontSee('Unfiltered Summary Visitor');

    $login = $this->postJson('/api/mobile/login', [
        'login' => $administrator->email,
        'password' => 'password',
    ])->assertCreated();
    $query = http_build_query($filters + [
        'from' => today()->toDateString(),
        'to' => today()->toDateString(),
    ]);

    $this->withToken($login->json('access_token'))
        ->getJson('/api/mobile/reports?'.$query)
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.rows.0.1', 'Filtered Summary Visitor')
        ->assertJsonPath('filters.office_id', $office->id);

    expect($otherRegistration->fresh()->status)->toBe('approved');
});
