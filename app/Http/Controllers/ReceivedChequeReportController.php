<?php

namespace App\Http\Controllers;

use App\Exports\ReceivedChequeReportExport;
use App\Services\ReceivedChequeReport;
use App\Support\PageAccessCatalog;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;

final class ReceivedChequeReportController extends Controller
{
    public function index(Request $request, ReceivedChequeReport $service)
    {
        abort_unless(PageAccessCatalog::userCanRoute($request->user(), 'finance.cheques.index'), 403);
        $format = $request->validate(['format' => 'sometimes|string|in:print,xlsx'])['format'] ?? 'screen';
        $report = $service->summary();

        if ($format === 'xlsx') {
            // The export binds customer names as literal text. Keep its binder local to this workbook.
            $binder = Cell::getValueBinder();
            try {
                $download = Excel::download(new ReceivedChequeReportExport($report), 'received-cheques-'.$report['today'].'.xlsx');
            } finally {
                Cell::setValueBinder($binder);
            }
            $download->headers->set('Cache-Control', 'private, no-store');

            return $download;
        }

        return response()->view('finance.received-cheques.report', [
            'report' => $report, 'print' => $format === 'print',
        ])->header('Cache-Control', 'private, no-store');
    }
}
