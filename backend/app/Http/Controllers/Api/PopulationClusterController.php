<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PopulationClusterController extends Controller
{
    public function index(Request $request)
    {
        if (! Schema::hasTable('population_cluster_results')) {
            return response()->json([
                'status' => 'error',
                'code' => 'SCHEMA_NOT_READY',
                'message' => 'Tabel hasil clustering kependudukan belum tersedia.',
                'data' => [],
            ], 503);
        }

        $validated = $request->validate([
            'tahun' => ['sometimes', 'integer', 'min:1', 'max:32767'],
            'cluster_id' => ['sometimes', 'integer', 'min:0'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DB::table('population_cluster_results');

        if (isset($validated['tahun'])) {
            $query->where('tahun', $validated['tahun']);
        }

        if (isset($validated['cluster_id'])) {
            $query->where('cluster_id', $validated['cluster_id']);
        }

        $results = $query
            ->orderBy('tahun', 'desc')
            ->orderBy('kode_wilayah')
            ->paginate($validated['per_page'] ?? 23);

        return response()->json([
            'status' => 'success',
            'message' => 'Hasil clustering kependudukan berhasil diambil.',
            'data' => $results->items(),
            'meta' => [
                'current_page' => $results->currentPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
                'last_page' => $results->lastPage(),
            ],
        ]);
    }

    public function summary(Request $request)
    {
        if (! Schema::hasTable('population_cluster_results')) {
            return response()->json([
                'status' => 'error',
                'code' => 'SCHEMA_NOT_READY',
                'message' => 'Tabel hasil clustering kependudukan belum tersedia.',
                'data' => [],
            ], 503);
        }

        $validated = $request->validate([
            'tahun' => ['sometimes', 'integer', 'min:1', 'max:32767'],
        ]);

        $query = DB::table('population_cluster_results');

        if (isset($validated['tahun'])) {
            $query->where('tahun', $validated['tahun']);
        }

        $data = $query
            ->selectRaw('tahun, cluster_id, COUNT(*) AS jumlah_wilayah')
            ->selectRaw('SUM(jumlah_penduduk) AS total_penduduk')
            ->groupBy('tahun', 'cluster_id')
            ->orderBy('tahun', 'desc')
            ->orderBy('cluster_id')
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Ringkasan clustering kependudukan berhasil diambil.',
            'data' => $data,
        ]);
    }
}
