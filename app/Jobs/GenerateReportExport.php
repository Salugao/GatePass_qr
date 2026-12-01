<?php

namespace App\Jobs;

use App\Models\ReportExport;
use App\Services\ReportExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateReportExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    public function __construct(public int $reportExportId) {}

    public function handle(ReportExportService $reports): void
    {
        $reportExport = ReportExport::query()->findOrFail($this->reportExportId);

        if ($reportExport->status !== 'queued' && $reportExport->status !== 'processing') {
            return;
        }

        $reportExport->update(['status' => 'processing']);
        $reports->generateQueued($reportExport);
    }

    public function failed(?Throwable $exception): void
    {
        ReportExport::query()->whereKey($this->reportExportId)->update([
            'status' => 'failed',
            'failure_reason' => $exception?->getMessage() ?? 'The export job failed.',
            'completed_at' => now(),
        ]);
    }
}
