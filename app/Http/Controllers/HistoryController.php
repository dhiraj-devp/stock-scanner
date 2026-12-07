<?php

namespace App\Http\Controllers;

use App\Models\StockScan;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HistoryController extends Controller
{
    public function index(Request $request): View
    {
        $query = StockScan::query()->latest('id');

        // Filter by Date
        if ($request->filled('date')) {
            $query->whereDate('scan_date', $request->input('date'));
        }

        // Filter by Market Direction
        if ($request->filled('direction')) {
            $query->where('market_direction', $request->input('direction'));
        }

        // Filter by Scan Type
        if ($request->filled('type')) {
            $query->where('scan_type', $request->input('type'));
        }

        // Filter by Status
        if ($request->filled('status')) {
            $query->where('scan_status', $request->input('status'));
        }

        $scans = $query->paginate(20)->withQueryString();

        return view('history.index', [
            'scans' => $scans,
            'filters' => [
                'date' => $request->input('date'),
                'direction' => $request->input('direction'),
                'type' => $request->input('type'),
                'status' => $request->input('status'),
            ],
        ]);
    }
}
