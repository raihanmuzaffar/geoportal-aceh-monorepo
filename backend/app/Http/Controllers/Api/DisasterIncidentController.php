<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Api\Concerns\ValidatesPostgisGeometry;
use App\Http\Controllers\Controller;
use App\Models\DisasterIncident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DisasterIncidentController extends Controller
{
    use IntegratesMasterRegion, ValidatesPostgisGeometry, RecordsSectorAuditLog;
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'disaster_type' => ['sometimes', 'string', 'max:100'],
            'regency' => ['sometimes', 'string', 'max:150'],
            'district' => ['sometimes', 'string', 'max:150'],
            'impact_level' => ['sometimes', 'in:Rendah,Sedang,Tinggi,Kritis'],
            'verification_status' => ['sometimes', 'in:pending,verified,rejected'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated)
            ->orderByDesc('occurred_at');
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $incidents = $query->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Data kejadian bencana berhasil diambil.',
            'data' => $incidents->getCollection()
                ->map(fn (DisasterIncident $incident) => $this->incidentData($incident))
                ->values(),
            'meta' => [
                'current_page' => $incidents->currentPage(),
                'per_page' => $incidents->perPage(),
                'total' => $incidents->total(),
                'last_page' => $incidents->lastPage(),
            ],
        ]);
    }

    public function geojson(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'disaster_type' => ['sometimes', 'string', 'max:100'],
            'regency' => ['sometimes', 'string', 'max:150'],
            'district' => ['sometimes', 'string', 'max:150'],
            'impact_level' => ['sometimes', 'in:Rendah,Sedang,Tinggi,Kritis'],
            'verification_status' => ['sometimes', 'in:pending,verified,rejected'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated);
        if ($request->user() === null) {
            $query->where('verification_status', '!=', 'rejected');
        }
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $incidents = $query
            ->orderByDesc('occurred_at')
            ->limit(5000)
            ->get();

        $features = $incidents->map(function (DisasterIncident $incident) {
            return [
                'type' => 'Feature',
                'id' => $incident->id,
                'geometry' => $incident->location?->toGeoJsonArray(),
                'properties' => $this->incidentProperties($incident),
            ];
        });

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    public function show(DisasterIncident $incident): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Detail kejadian bencana berhasil diambil.',
            'data' => $this->incidentData($incident),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);

        $validated['location'] = $this->parsePointWithSrid(
            $validated['location']
        );

        $incident = DB::transaction(function () use ($request, $validated): DisasterIncident {
            $incident = DisasterIncident::query()->create($validated)->refresh();

            $this->recordSectorAuditLog(
                $request,
                'kebencanaan',
                'create',
                $incident,
                before: null,
                after: $this->snapshotSectorAttributes($incident),
                changedFields: array_keys($validated),
            );

            return $incident;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Kejadian bencana berhasil ditambahkan.',
            'data' => $this->incidentData($incident),
        ], 201);
    }

    public function update(
        Request $request,
        DisasterIncident $incident
    ): JsonResponse {
        $validated = $request->validate($this->rules(required: false));
        $validated = $this->mergeResolvedRegionColumns($validated, $incident);

        if (array_key_exists('location', $validated)) {
            $validated['location'] = $this->parsePointWithSrid(
                $validated['location']
            );
        }

        $updated = DB::transaction(function () use ($request, $incident, $validated): DisasterIncident {
            $before = $this->snapshotSectorAttributes($incident);
            $incident->update($validated);
            $fresh = $incident->refresh();

            $this->recordSectorAuditLog(
                $request,
                'kebencanaan',
                'update',
                $fresh,
                before: $before,
                after: $this->snapshotSectorAttributes($fresh),
                changedFields: array_keys($validated),
            );

            return $fresh;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kejadian bencana berhasil diperbarui.',
            'data' => $this->incidentData($updated),
        ]);
    }

    public function verify(
        Request $request,
        DisasterIncident $incident
    ): JsonResponse {
        $validated = $request->validate([
            'verification_status' => [
                'required',
                'in:pending,verified,rejected',
            ],
        ]);

        $previousStatus = $incident->verification_status;

        $updated = DB::transaction(function () use ($request, $incident, $validated, $previousStatus): DisasterIncident {
            $incident->update([
                'verification_status' => $validated['verification_status'],
            ]);
            $fresh = $incident->refresh();

            $this->recordSectorAuditLog(
                $request,
                'kebencanaan',
                'verify',
                $fresh,
                before: ['verification_status' => $previousStatus],
                after: ['verification_status' => $fresh->verification_status],
                changedFields: ['verification_status'],
            );

            return $fresh;
        });

        Log::info('Disaster incident verification status changed.', [
            'incident_id' => $updated->id,
            'previous_status' => $previousStatus,
            'new_status' => $updated->verification_status,
            'verified_by' => $request->user()?->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Status verifikasi kejadian berhasil diperbarui.',
            'data' => $this->incidentData($updated),
        ]);
    }

    public function destroy(Request $request, DisasterIncident $incident): JsonResponse
    {
        DB::transaction(function () use ($request, $incident): void {
            $before = $this->snapshotSectorAttributes($incident);
            $incident->delete();

            $this->recordSectorAuditLog(
                $request,
                'kebencanaan',
                'delete',
                $incident,
                before: $before,
                after: null,
                changedFields: array_keys($before),
            );
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kejadian bencana berhasil dihapus.',
            'data' => null,
        ]);
    }

    private function filteredQuery(array $filters)
    {
        $query = DisasterIncident::query()
            ->withMasterRegions()
            ->when(
                $filters['disaster_type'] ?? null,
                fn ($query, $value) => $query->where('disaster_type', $value)
            )
            ->when(
                $filters['regency'] ?? null,
                fn ($query, $value) => $query->where('regency', $value)
            )
            ->when(
                $filters['district'] ?? null,
                fn ($query, $value) => $query->where('district', $value)
            )
            ->when(
                $filters['impact_level'] ?? null,
                fn ($query, $value) => $query->where('impact_level', $value)
            )
            ->when(
                $filters['verification_status'] ?? null,
                fn ($query, $value) => $query->where('verification_status', $value)
            )
            ->when(
                $filters['date_from'] ?? null,
                fn ($query, $value) => $query->whereDate('occurred_at', '>=', $value)
            )
            ->when(
                $filters['date_to'] ?? null,
                fn ($query, $value) => $query->whereDate('occurred_at', '<=', $value)
            );

        return $this->applyRegionFilters($query, $filters);
    }

    private function rules(bool $required = true): array
    {
        $presence = $required
            ? ['required']
            : ['sometimes', 'required'];

        return array_merge(
            [
                'disaster_type' => [...$presence, 'string', 'max:100'],
                'location_name' => [...$presence, 'string', 'max:255'],
                'regency' => [...$presence, 'string', 'max:150'],
                'district' => ['sometimes', 'nullable', 'string', 'max:150'],
                'occurred_at' => [...$presence, 'date'],
                'impact_level' => [...$presence, 'in:Rendah,Sedang,Tinggi,Kritis'],
                'affected_people' => ['sometimes', 'integer', 'min:0'],
                'casualties' => ['sometimes', 'integer', 'min:0'],
                'displaced_people' => ['sometimes', 'integer', 'min:0'],
                'damage_summary' => ['sometimes', 'nullable', 'string'],
                'source_name' => [...$presence, 'string', 'max:255'],
                'source_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
                // Status verifikasi hanya dapat diubah melalui endpoint admin.
                'verification_status' => ['prohibited'],
            ],
            $this->regionWriteRules(),
            $this->pointGeometryRules(
                'location',
                $presence,
                'Lokasi harus berupa GeoJSON Point yang valid dan tidak boleh kosong.',
            ),
        );
    }

    private function incidentProperties(DisasterIncident $incident): array
    {
        return array_merge([
            'id' => $incident->id,
            'disaster_type' => $incident->disaster_type,
            'location_name' => $incident->location_name,
            'regency' => $incident->regency,
            'district' => $incident->district,
            'occurred_at' => $incident->occurred_at?->toIso8601String(),
            'impact_level' => $incident->impact_level,
            'affected_people' => $incident->affected_people,
            'casualties' => $incident->casualties,
            'displaced_people' => $incident->displaced_people,
            'damage_summary' => $incident->damage_summary,
            'source_name' => $incident->source_name,
            'source_reference' => $incident->source_reference,
            'verification_status' => $incident->verification_status,
        ], $this->regionResponseData($incident));
    }

    private function incidentData(DisasterIncident $incident): array
    {
        return [
            'id' => $incident->id,
            ...$this->incidentProperties($incident),
            'location' => $incident->location?->toGeoJsonArray(),
            'created_at' => $incident->created_at,
            'updated_at' => $incident->updated_at,
        ];
    }
}
