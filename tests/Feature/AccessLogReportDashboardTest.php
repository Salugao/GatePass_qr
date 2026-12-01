<?php

use App\Jobs\GenerateReportExport;
use App\Mail\ReportExportReady;
use App\Models\AccessEvent;
use App\Models\Gate;
use App\Models\GateAlert;
use App\Models\GateTransaction;
use App\Models\LabAccessLog;
use App\Models\Laboratory;
use App\Models\Member;
use App\Models\ReportExport;
use App\Models\User;
use App\Models\VisitorRegistration;
use App\Services\ReportExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function createReportAccessEvent(array $attributes = []): AccessEvent
{
    $holder = $attributes['user_id'] ?? User::factory()->create(['role' => 'student'])->id;
    $actor = $attributes['actor_id'] ?? User::factory()->create(['role' => 'security'])->id;

    return AccessEvent::query()->create(array_merge([
        'user_id' => $holder,
        'actor_id' => $actor,
        'credential_type' => 'digital_id',
        'zone' => 'campus',
        'direction' => 'entry',
        'location' => 'Main Gate',
        'result' => 'allowed',
        'scanned_at' => now(),
        'scan_uuid' => (string) Str::uuid(),
    ], $attributes));
}

function reportDateRange(int $months = 0): array
{
    $from = today()->subMonths($months)->startOfMonth();
    $to = $months > 0 ? $from->copy()->addMonths(2) : $from->copy()->endOfMonth();

    return [$from->toDateString(), $to->toDateString()];
}

it('shows administrators maintenance and cross-dashboard reports without scanner or Digital ID links', function () {
    $administrator = User::factory()->create(['role' => 'administrator']);

    $this->actingAs($administrator)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('WORKSPACE')
        ->assertDontSee('Scan access')
        ->assertDontSee(route('scanner'))
        ->assertDontSee('Verify credential')
        ->assertDontSee('Digital ID')
        ->assertSee(route('members.index'))
        ->assertSee(route('admin.laboratories.index'))
        ->assertSee(route('admin.security.index'))
        ->assertSee(route('reports.index'))
        ->assertSee(route('admin.laboratories.reports'))
        ->assertSee(route('logs.index'))
        ->assertSee(route('audit.index'))
        ->assertSee(route('backup.store'));
});

it('caps log results at 1,000 and prevents lab staff from querying campus activity', function () {
    $security = User::factory()->create(['role' => 'security']);
    $member = User::factory()->create(['role' => 'student', 'name' => 'Visible Student']);
    for ($index = 0; $index < 1002; $index++) {
        createReportAccessEvent([
            'user_id' => $member->id,
            'actor_id' => $security->id,
            'scanned_at' => now()->subSeconds($index),
        ]);
    }

    $this->actingAs($security)->get(route('logs.index'))
        ->assertOk()
        ->assertSee('Showing the first 1,000 of 1,002 records')
        ->assertSee('1,000 record(s) shown');

    $laboratory = Laboratory::factory()->create(['name' => 'Science Lab 4', 'must_change_password' => false]);
    $laboratoryUser = User::factory()->create(['role' => 'laboratory', 'laboratory_id' => $laboratory->id]);
    createReportAccessEvent([
        'user_id' => $member->id,
        'actor_id' => $laboratoryUser->id,
        'zone' => 'laboratory',
        'location' => 'Science Lab 4 Room 100',
    ]);
    $otherLabUser = User::factory()->create(['role' => 'laboratory', 'laboratory_id' => Laboratory::factory()]);
    createReportAccessEvent([
        'user_id' => $member->id,
        'actor_id' => $otherLabUser->id,
        'zone' => 'laboratory',
        'location' => 'Other Lab Room 200',
    ]);
    createReportAccessEvent([
        'user_id' => $member->id,
        'actor_id' => $laboratoryUser->id,
        'zone' => 'campus',
        'location' => 'Restricted Gate',
    ]);

    $this->actingAs($laboratoryUser)->withSession(['laboratory_workspace_id' => $laboratory->id])->get(route('logs.index', ['zone' => 'campus']))
        ->assertOk()
        ->assertSee('Science Lab 4')
        ->assertDontSee('Restricted Gate')
        ->assertDontSee('Other Lab Room 200');
});

it('shows laboratory visitors, scan logs, and reports only for the signed-in laboratory', function (): void {
    $laboratory = Laboratory::factory()->create(['name' => 'Smartroom', 'room' => 'Room 12', 'must_change_password' => false]);
    $laboratoryUser = User::factory()->create(['role' => 'laboratory', 'laboratory_id' => $laboratory->id]);
    $otherLaboratory = Laboratory::factory()->create(['name' => 'Other Lab', 'must_change_password' => false]);
    $otherLaboratoryUser = User::factory()->create(['role' => 'laboratory', 'laboratory_id' => $otherLaboratory->id]);

    $visitor = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Smartroom Visitor',
        'contact_number' => '09171234567',
        'id_type' => 'school',
        'id_number' => 'VIS-SMART-1',
        'purpose' => 'Visitor pass check',
        'destination' => 'Smartroom',
        'visit_date' => today(),
        'status' => 'approved',
    ]);
    $otherVisitor = VisitorRegistration::query()->create([
        'tracking_code' => (string) Str::uuid(),
        'name' => 'Other Lab Visitor',
        'contact_number' => '09171234568',
        'id_type' => 'school',
        'id_number' => 'VIS-OTHER-1',
        'purpose' => 'Visitor pass check',
        'destination' => 'Other Lab',
        'visit_date' => today(),
        'status' => 'approved',
    ]);
    createReportAccessEvent([
        'visitor_registration_id' => $visitor->id,
        'actor_id' => $laboratoryUser->id,
        'zone' => 'laboratory',
        'location' => 'Smartroom',
        'result' => 'denied',
    ]);
    createReportAccessEvent([
        'visitor_registration_id' => $otherVisitor->id,
        'actor_id' => $otherLaboratoryUser->id,
        'zone' => 'laboratory',
        'location' => 'Other Lab Room 200',
        'result' => 'denied',
    ]);
    $member = Member::factory()->create(['name' => 'Smartroom Report Member', 'institutional_id' => 'SMART-REP-1']);
    LabAccessLog::factory()->create([
        'member_id' => $member->id,
        'laboratory_id' => $laboratory->id,
        'actor_id' => $laboratoryUser->id,
    ]);
    LabAccessLog::factory()->create([
        'laboratory_id' => $otherLaboratory->id,
        'actor_id' => $otherLaboratoryUser->id,
    ]);

    $this->actingAs($laboratoryUser)->withSession(['laboratory_workspace_id' => $laboratory->id]);
    $this->get(route('laboratory.dashboard', $laboratory->code))
        ->assertOk()
        ->assertDontSee('Record exit')
        ->assertDontSee('Change password');
    $this->get(route('laboratory.visitors'))
        ->assertOk()
        ->assertSee('Smartroom Visitor')
        ->assertDontSee('Other Lab Visitor');
    $this->get(route('logs.index'))
        ->assertOk()
        ->assertSee('Smartroom')
        ->assertDontSee('Other Lab Room 200');
    $this->get(route('reports.index'))
        ->assertOk()
        ->assertSee('Smartroom reports')
        ->assertSee('Smartroom Report Member')
        ->assertDontSee('Other Lab');
});

it('rejects reversed access-log and report date ranges', function () {
    $admin = User::factory()->create(['role' => 'administrator']);

    $this->actingAs($admin)->get(route('logs.index', [
        'from' => '2026-03-20',
        'to' => '2026-03-19',
    ]))->assertSessionHasErrors('to');

    $this->post(route('reports.export'), [
        'report_type' => 'occupancy',
        'format' => 'csv',
        'from' => '2026-03-20',
        'to' => '2026-03-19',
    ])->assertSessionHasErrors('to');
});

it('searches access logs by institutional ID and applies date boundaries', function () {
    $administrator = User::factory()->create(['role' => 'administrator']);
    $member = User::factory()->create(['role' => 'student', 'name' => 'Searchable Student', 'id_number' => 'ID-SEARCH-42']);
    createReportAccessEvent([
        'user_id' => $member->id,
        'actor_id' => $administrator->id,
        'scanned_at' => Carbon::parse('2026-05-08 23:59:59'),
    ]);
    createReportAccessEvent([
        'user_id' => $member->id,
        'actor_id' => $administrator->id,
        'location' => 'Outside requested date',
        'scanned_at' => Carbon::parse('2026-05-09 00:00:00'),
    ]);

    $this->actingAs($administrator)->get(route('logs.index', [
        'id_number' => 'SEARCH-42',
        'from' => '2026-05-08',
        'to' => '2026-05-08',
    ]))
        ->assertOk()
        ->assertSee('Searchable Student')
        ->assertDontSee('Outside requested date');
});

it('generates CSV and PDF exports and audits each request', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    $gate = Gate::factory()->create(['name' => 'North Gate']);
    [$from, $to] = reportDateRange();
    GateTransaction::factory()->create([
        'gate_id' => $gate->id,
        'at' => today()->setTime(9, 0),
    ]);

    $csvResponse = $this->actingAs($admin)->post(route('reports.export'), [
        'report_type' => 'occupancy',
        'format' => 'csv',
        'from' => $from,
        'to' => $to,
    ]);

    $csvResponse->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    $csv = $csvResponse->streamedContent();
    expect($csv)->toContain('"Subject type","Subject ID",Gate,Direction')
        ->and($csv)->toContain('North Gate');

    $pdfResponse = $this->post(route('reports.export'), [
        'report_type' => 'occupancy',
        'format' => 'pdf',
        'from' => $from,
        'to' => $to,
    ]);
    $pdfResponse->assertOk()->assertHeader('content-type', 'application/pdf');

    $pdf = $pdfResponse->streamedContent();
    expect($pdf)->toStartWith('%PDF-1.4')
        ->and($pdf)->toEndWith('%%EOF');
    $this->assertDatabaseCount('audit_logs', 2);
});

it('does not create an export for an empty query and restricts incident reports to administrators', function () {
    $admin = User::factory()->create(['role' => 'administrator']);
    [$from, $to] = reportDateRange();

    $this->actingAs($admin)->post(route('reports.export'), [
        'report_type' => 'occupancy',
        'format' => 'csv',
        'from' => $from,
        'to' => $to,
    ])->assertRedirect()->assertSessionHas('warning');
    $this->assertDatabaseCount('report_exports', 0);

    $security = User::factory()->create(['role' => 'security']);
    $this->actingAs($security)->get(route('reports.index', ['report_type' => 'incident_log']))
        ->assertForbidden();
    $this->post(route('reports.export'), [
        'report_type' => 'incident_log',
        'format' => 'csv',
        'from' => $from,
        'to' => $to,
    ])->assertForbidden();

    Storage::fake('local');
    Storage::disk('local')->put('report-exports/incident.pdf', 'restricted report');
    $incidentExport = ReportExport::query()->create([
        'user_id' => $security->id,
        'report_type' => 'incident_log',
        'format' => 'pdf',
        'filters' => ['from' => $from, 'to' => $to],
        'status' => 'ready',
        'file_path' => 'report-exports/incident.pdf',
    ]);

    $this->get(route('reports.index'))->assertDontSee('Incident log');
    $this->get(route('reports.exports.show', $incidentExport))->assertForbidden();
    $signedDownload = URL::temporarySignedRoute(
        'reports.exports.download',
        now()->addHour(),
        ['reportExport' => $incidentExport->id],
    );
    $this->get($signedDownload)->assertForbidden();

    $incidentExport->update(['status' => 'failed']);
    $this->post(route('reports.exports.retry', $incidentExport))->assertForbidden();
});

it('queues long reports, generates a signed downloadable file, and emails the owner', function () {
    Storage::fake('local');
    Mail::fake();
    Queue::fake();
    $admin = User::factory()->create(['role' => 'administrator']);
    $gate = Gate::factory()->create();
    [$from, $to] = reportDateRange(4);
    GateTransaction::factory()->create([
        'gate_id' => $gate->id,
        'at' => Carbon::parse($from)->addDay(),
    ]);

    $this->actingAs($admin)->post(route('reports.export'), [
        'report_type' => 'occupancy',
        'format' => 'pdf',
        'from' => $from,
        'to' => $to,
    ])->assertRedirect();

    $reportExport = ReportExport::query()->firstOrFail();
    expect($reportExport->status)->toBe('queued')
        ->and($reportExport->filters)->toMatchArray(['from' => $from, 'to' => $to]);
    Queue::assertPushed(GenerateReportExport::class, fn (GenerateReportExport $job): bool => $job->reportExportId === $reportExport->id);

    app(ReportExportService::class)->generateQueued($reportExport);
    $reportExport->refresh();
    expect($reportExport->status)->toBe('ready')
        ->and($reportExport->row_count)->toBe(1);
    Storage::disk('local')->assertExists($reportExport->file_path);
    expect(Storage::disk('local')->get($reportExport->file_path))->toStartWith('%PDF-1.4');
    Mail::assertSent(ReportExportReady::class);
    $this->assertDatabaseHas('audit_logs', ['action' => 'report.export_completed']);

    $page = $this->get(route('reports.exports.show', $reportExport))->assertOk();
    preg_match('/href="([^"]*\/reports\/exports\/'.$reportExport->id.'\/download[^"]*)"/', $page->getContent(), $matches);
    expect($matches[1] ?? null)->not->toBeNull();
    $signedDownload = html_entity_decode($matches[1]);
    expect(URL::hasValidSignature(request()->create($signedDownload)))->toBeTrue();
    $this->get($signedDownload)->assertOk()->assertDownload();
});

it('retries failed cached exports and saves dashboard preferences only for authorized roles', function () {
    Queue::fake();
    $admin = User::factory()->create(['role' => 'administrator']);
    $failedExport = ReportExport::query()->create([
        'user_id' => $admin->id,
        'report_type' => 'occupancy',
        'format' => 'csv',
        'filters' => ['from' => '2026-01-01', 'to' => '2026-02-01'],
        'status' => 'failed',
        'failure_reason' => 'Temporary storage failure.',
    ]);

    $this->actingAs($admin)->post(route('reports.exports.retry', $failedExport))
        ->assertRedirect(route('reports.exports.show', $failedExport));
    expect($failedExport->fresh()->status)->toBe('queued');
    Queue::assertPushed(GenerateReportExport::class, fn (GenerateReportExport $job): bool => $job->reportExportId === $failedExport->id);
    $this->assertDatabaseHas('audit_logs', ['action' => 'report.export_retry_requested']);

    $widgets = ['activity', 'quick_access', 'metrics'];
    $this->putJson(route('api.dashboard.preferences'), ['widgets' => $widgets])
        ->assertOk()
        ->assertJsonPath('widgets.0', 'activity');
    expect($admin->fresh()->dashboard_widget_order)->toBe($widgets);

    $this->putJson(route('api.dashboard.preferences'), ['widgets' => ['metrics', 'metrics', 'activity']])
        ->assertUnprocessable();

    $labUser = User::factory()->create(['role' => 'laboratory']);
    $this->actingAs($labUser)->get(route('dashboard'))->assertRedirect(route('laboratory.login'));
    $this->getJson(route('api.dashboard'))->assertForbidden();
});

it('scopes the live dashboard feed for security and returns unresolved emergency alerts', function () {
    $security = User::factory()->create(['role' => 'security']);
    $member = User::factory()->create(['role' => 'student']);
    createReportAccessEvent([
        'user_id' => $member->id,
        'actor_id' => $security->id,
        'zone' => 'campus',
        'location' => 'Main Gate',
    ]);
    createReportAccessEvent([
        'user_id' => $member->id,
        'actor_id' => $security->id,
        'zone' => 'office',
        'location' => 'Finance',
    ]);
    GateAlert::factory()->create([
        'type' => 'emergency',
        'message' => 'Emergency evacuation initiated.',
    ]);

    $response = $this->actingAs($security)->getJson(route('api.dashboard'))
        ->assertOk()
        ->assertJsonPath('recentEvents.0.zone', 'campus')
        ->assertJsonPath('emergency.message', 'Emergency evacuation initiated.')
        ->assertJsonPath('memberCount', null);

    expect(collect($response->json('recentEvents'))->every(fn (array $event): bool => $event['zone'] === 'campus'))->toBeTrue();
});
