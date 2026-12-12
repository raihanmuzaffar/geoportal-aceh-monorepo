<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Records sanitized, non-PII audit log entries for five-sector domain mutations.
 */
trait RecordsSectorAuditLog
{
    /**
     * @var array<int, string>
     */
    private const REDACTED_AUDIT_FIELDS = [
        'owner_name',
        'nama_petani',
        'catatan_terbatas',
        'password',
        'remember_token',
        'nik_encrypted',
        'nik_hmac',
        'nik_last4',
        'nama_lengkap',
        'tempat_lahir_encrypted',
        'tanggal_lahir_encrypted',
        'alamat_ktp_encrypted',
        'nomor_kk_encrypted',
        'nomor_kk_hmac',
        'alamat_domisili_encrypted',
        'catatan_terbatas_encrypted',
        'alamat_encrypted',
        'keterangan_terbatas_encrypted',
        'catatan_penyaluran_encrypted',
        'alasan_encrypted',
        'dokumen_pendukung_ref',
        'dokumen_penyaluran_ref',
        'token',
        'app_key',
    ];

    /**
     * @var array<int, string>
     */
    private const GEOMETRY_AUDIT_FIELDS = [
        'location',
        'area',
        'boundary',
        'geom',
    ];

    /**
     * Persist an audit log row inside the active transaction after mutation succeeds.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<int, string>  $changedFields
     */
    protected function recordRegionAuditLog(
        Request $request,
        string $entity,
        string $operation,
        Model $record,
        ?array $before = null,
        ?array $after = null,
        array $changedFields = [],
    ): void {
        $this->persistSanitizedAuditLog(
            $request,
            "region.{$entity}.{$operation}",
            ['entity' => $entity, 'sector' => 'master_wilayah'],
            $record,
            $before,
            $after,
            $changedFields,
        );
    }

    /**
     * Persist an audit log row inside the active transaction after mutation succeeds.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<int, string>  $changedFields
     */
    protected function recordSectorAuditLog(
        Request $request,
        string $sector,
        string $operation,
        Model $record,
        ?array $before = null,
        ?array $after = null,
        array $changedFields = [],
    ): void {
        $this->persistSanitizedAuditLog(
            $request,
            "sector.{$sector}.{$operation}",
            ['sector' => $sector, 'entity' => class_basename($record)],
            $record,
            $before,
            $after,
            $changedFields,
        );
    }

    /**
     * Persist a privacy-redacted audit log row for sensitive resident/household modules.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<int, string>  $changedFields
     */
    protected function recordResidentAuditLog(
        Request $request,
        string $module,
        string $operation,
        Model $record,
        ?array $before = null,
        ?array $after = null,
        array $changedFields = [],
    ): void {
        $this->persistSanitizedAuditLog(
            $request,
            "resident.{$module}.{$operation}",
            [
                'module' => $module,
                'entity' => class_basename($record),
                'actor_role' => $request->user()?->role,
            ],
            $record,
            $before,
            $after,
            $changedFields,
        );
    }

    protected function recordDeniedResidentAccess(
        Request $request,
        string $module,
        string $reason,
        ?int $recordId = null,
    ): void {
        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => "resident.{$module}.access_denied",
            'auditable_type' => $module,
            'auditable_id' => $recordId ?? 0,
            'changes' => [
                'module' => $module,
                'operation' => 'access_denied',
                'actor_role' => $request->user()?->role,
                'reason' => mb_substr($reason, 0, 180),
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<int, string>  $changedFields
     */
    private function persistSanitizedAuditLog(
        Request $request,
        string $action,
        array $context,
        Model $record,
        ?array $before = null,
        ?array $after = null,
        array $changedFields = [],
    ): void {
        $sanitizedBefore = $before !== null ? $this->sanitizeAuditAttributes($before) : null;
        $sanitizedAfter = $after !== null ? $this->sanitizeAuditAttributes($after) : null;

        AuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'action' => $action,
            'auditable_type' => $record::class,
            'auditable_id' => $record->getKey(),
            'changes' => array_merge($context, [
                'record_id' => $record->getKey(),
                'operation' => last(explode('.', $action)) ?: 'mutation',
                'changed_fields' => array_values(array_unique($changedFields)),
                'before' => $sanitizedBefore,
                'after' => $sanitizedAfter,
            ]),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * Snapshot model attributes safely without exposing PII or raw geometry coordinate arrays.
     *
     * @return array<string, mixed>
     */
    protected function snapshotSectorAttributes(Model $record): array
    {
        $attributes = [];
        foreach (array_keys($record->getAttributes()) as $key) {
            $attributes[$key] = $record->getAttribute($key);
        }

        return $this->sanitizeAuditAttributes($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function sanitizeAuditAttributes(array $attributes): array
    {
        $clean = [];
        foreach ($attributes as $key => $value) {
            if (in_array($key, ['created_at', 'updated_at'], true)) {
                continue;
            }
            if (in_array($key, self::REDACTED_AUDIT_FIELDS, true)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }
            if (in_array($key, self::GEOMETRY_AUDIT_FIELDS, true)) {
                $clean[$key] = '[GEOMETRY_SRID_4326]';
                continue;
            }
            if (is_object($value)) {
                $clean[$key] = method_exists($value, '__toString')
                    ? (string) $value
                    : '[OBJECT]';
                continue;
            }
            $clean[$key] = $value;
        }

        return $clean;
    }
}
