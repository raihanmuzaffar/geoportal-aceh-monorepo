<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\AgriculturalLand;
use App\Models\AuditLog;
use App\Models\District;
use App\Models\EducationLevel;
use App\Models\Province;
use App\Models\Regency;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SectorSupportingModulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian modul pendukung memerlukan PostgreSQL geoportal_test.');
        }

        $this->assertSame(
            'geoportal_test',
            DB::connection()->getDatabaseName(),
            'Pengujian modul pendukung wajib berjalan di geoportal_test.',
        );

        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * @return array{user: User, headers: array<string, string>}
     */
    private function authAs(string $role): array
    {
        $this->app['auth']->forgetGuards();

        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
        $token = $user->createToken("supporting-test-{$role}")->plainTextToken;

        return [
            'user' => $user,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ];
    }

    /**
     * Reset cached Sanctum guard between role switches in the same test method.
     *
     * @param  array{user: User, headers: array<string, string>}  $actor
     */
    private function asActor(array $actor): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($actor['headers']);
    }

    /**
     * @return array{province: Province, regency: Regency, district: District}
     */
    private function createTestRegionHierarchy(): array
    {
        $province = Province::query()->firstOrCreate(
            ['kode_provinsi' => '11'],
            ['nama_provinsi' => 'ACEH'],
        );

        $regency = Regency::query()->create([
            'province_id' => $province->id,
            'kode_kabupaten_kota' => '11.98',
            'nama_kabupaten_kota' => 'Kabupaten Uji Pendukung',
            'tipe_wilayah' => 'Kabupaten',
        ]);

        $district = District::query()->create([
            'regency_id' => $regency->id,
            'kode_kecamatan' => '11.98.01',
            'nama_kecamatan' => 'Kecamatan Uji Satu',
            'kode_bps' => '119801',
            'latitude' => 5.55,
            'longitude' => 95.32,
        ]);

        return compact('province', 'regency', 'district');
    }

    /**
     * @return array<string, mixed>
     */
    private function pointPayload(float $lng = 95.32, float $lat = 5.55): array
    {
        return [
            'type' => 'Point',
            'coordinates' => [$lng, $lat],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function multiPolygonPayload(): array
    {
        return [
            'type' => 'MultiPolygon',
            'coordinates' => [
                [
                    [
                        [95.31, 5.54],
                        [95.33, 5.54],
                        [95.33, 5.56],
                        [95.31, 5.56],
                        [95.31, 5.54],
                    ],
                ],
            ],
        ];
    }

    public function test_instansi_and_anggota_crud_multi_agency_rbac_and_history(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'id_kantor'));
        $this->assertTrue(Schema::hasTable('instansi_kantor'));
        $this->assertTrue(Schema::hasTable('anggota_instansi'));

        ['regency' => $regency] = $this->createTestRegionHierarchy();

        $admin = $this->authAs('admin');
        $operator = $this->authAs('operator');
        $otherUser = $this->authAs('user');
        $adminMl = $this->authAs('admin_ml');

        // 1. Admin creates 2 agencies
        $agency1Res = $this->asActor($admin)->postJson('/api/v1/instansi', [
            'kode_kantor' => 'DISKOMINFOSA-TST',
            'nama_kantor' => 'Dinas Komunikasi Aceh Test',
            'domain_sistem' => 'tata_kelola',
            'alamat_kantor' => 'Jl. Sultan Alauddin No. 1',
            'regency_id' => $regency->id,
        ]);
        $agency1Res->assertStatus(201)->assertJsonPath('data.kode_kantor', 'DISKOMINFOSA-TST');
        $agency1Id = (int) $agency1Res->json('data.id');

        $agency2Res = $this->asActor($admin)->postJson('/api/v1/instansi', [
            'kode_kantor' => 'BAPPEDA-TST',
            'nama_kantor' => 'Bappeda Aceh Test',
            'domain_sistem' => 'perencanaan',
        ]);
        $agency2Res->assertStatus(201);
        $agency2Id = (int) $agency2Res->json('data.id');

        // 2. Multi-agency membership allowed for one user across two agencies
        $m1Res = $this->asActor($admin)->postJson('/api/v1/anggota-instansi', [
            'id_kantor' => $agency1Id,
            'id_user' => $operator['user']->id,
            'jabatan' => 'Operator SIG',
            'status_keanggotaan' => 'aktif',
            'is_primary' => true,
        ]);
        $m1Res->assertStatus(201)->assertJsonPath('data.is_primary', true);
        $member1Id = (int) $m1Res->json('data.id');

        $m2Res = $this->asActor($admin)->postJson('/api/v1/anggota-instansi', [
            'id_kantor' => $agency2Id,
            'id_user' => $operator['user']->id,
            'jabatan' => 'Kontributor Data Wilayah',
            'status_keanggotaan' => 'aktif',
        ]);
        $m2Res->assertStatus(201);

        // Duplicate (id_kantor, id_user) rejected cleanly
        $this->asActor($admin)->postJson('/api/v1/anggota-instansi', [
            'id_kantor' => $agency1Id,
            'id_user' => $operator['user']->id,
            'jabatan' => 'Duplikat',
        ])->assertStatus(422);

        // Other user membership
        $otherMemberRes = $this->asActor($admin)->postJson('/api/v1/anggota-instansi', [
            'id_kantor' => $agency1Id,
            'id_user' => $otherUser['user']->id,
            'jabatan' => 'Pembaca Instansi',
        ]);
        $otherMemberRes->assertStatus(201);
        $otherMemberId = (int) $otherMemberRes->json('data.id');

        // 3. Deactivation preserves history
        $deactRes = $this->asActor($admin)
            ->patchJson("/api/v1/anggota-instansi/{$member1Id}/deactivate");
        $deactRes->assertStatus(200)
            ->assertJsonPath('data.status_keanggotaan', 'nonaktif');
        $this->assertNotNull(AgencyMember::query()->find($member1Id)?->ended_at);

        // 4. Delete guard 409 when agency has members
        $this->asActor($admin)
            ->deleteJson("/api/v1/instansi/{$agency1Id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'AGENCY_HAS_MEMBERS');

        // 5. RBAC: operator can list agencies, sees only own memberships, blocked from IDOR
        $this->asActor($operator)->getJson('/api/v1/instansi')->assertStatus(200);
        $ownList = $this->asActor($operator)->getJson('/api/v1/anggota-instansi');
        $ownList->assertStatus(200);
        $this->assertSame(2, count($ownList->json('data')));

        $this->asActor($operator)
            ->getJson('/api/v1/anggota-instansi?id_user=' . $otherUser['user']->id)
            ->assertStatus(403);
        $this->asActor($operator)
            ->getJson("/api/v1/anggota-instansi/{$otherMemberId}")
            ->assertStatus(403);
        $this->asActor($operator)
            ->postJson('/api/v1/instansi', ['kode_kantor' => 'X', 'nama_kantor' => 'X'])
            ->assertStatus(403);

        // 6. RBAC: admin_ml blocked completely from agency & member endpoints
        $this->asActor($adminMl)->getJson('/api/v1/instansi')->assertStatus(403);
        $this->asActor($adminMl)->getJson('/api/v1/anggota-instansi')->assertStatus(403);

        // 7. Audit log recorded with sector instansi
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.instansi.create',
            'auditable_id' => $agency1Id,
        ]);
    }

    public function test_education_levels_crud_and_school_linkage_validation(): void
    {
        ['regency' => $regency] = $this->createTestRegionHierarchy();

        $admin = $this->authAs('admin');
        $operator = $this->authAs('operator');

        // Create master education level
        $lvlRes = $this->asActor($admin)->postJson('/api/pendidikan/jenjang', [
            'kode_jenjang' => 'SMA-TST',
            'nama_jenjang' => 'Sekolah Menengah Atas Uji',
            'status_aktif' => true,
            'urutan' => 10,
        ]);
        $lvlRes->assertStatus(201)->assertJsonPath('data.kode_jenjang', 'SMA-TST');
        $lvlId = (int) $lvlRes->json('data.id');

        $smaMaster = EducationLevel::query()->firstOrCreate(
            ['kode_jenjang' => 'SMA'],
            ['nama_jenjang' => 'Sekolah Menengah Atas', 'status_aktif' => true, 'urutan' => 3],
        );

        // Operator cannot create master jenjang
        $this->asActor($operator)->postJson('/api/pendidikan/jenjang', [
            'kode_jenjang' => 'OP-FAIL',
            'nama_jenjang' => 'Blocked',
        ])->assertStatus(403);

        // School create with mismatched jenjang_id vs level ('SD' vs 'SMA') rejected
        $this->asActor($operator)->postJson('/api/pendidikan/schools', [
            'name' => 'SD Mismatch Uji',
            'level' => 'SD',
            'jenjang_id' => $smaMaster->id,
            'status' => 'Negeri',
            'location' => $this->pointPayload(95.32, 5.55),
            'regency_id' => $regency->id,
        ])->assertStatus(422);

        // School create with consistent jenjang_id succeeds
        $schoolRes = $this->asActor($operator)->postJson('/api/pendidikan/schools', [
            'name' => 'SMA Negeri Uji Integrasi',
            'level' => 'SMA',
            'jenjang_id' => $smaMaster->id,
            'status' => 'Negeri',
            'location' => $this->pointPayload(95.32, 5.55),
            'regency_id' => $regency->id,
        ]);
        $schoolRes->assertStatus(201)->assertJsonPath('data.jenjang_id', $smaMaster->id);

        // Delete master jenjang still in use -> 409
        $this->asActor($admin)
            ->deleteJson("/api/pendidikan/jenjang/{$smaMaster->id}")
            ->assertStatus(409);

        // Delete unused master jenjang -> 200
        $this->asActor($admin)
            ->deleteJson("/api/pendidikan/jenjang/{$lvlId}")
            ->assertStatus(200);

        $this->assertNotNull(School::query()->where('name', 'SMA Negeri Uji Integrasi')->first());
    }

    public function test_health_services_crud_active_guard_and_zero_patient_pii(): void
    {
        $this->assertFalse(Schema::hasColumn('layanan_kesehatan', 'nama_pasien'));
        $this->assertFalse(Schema::hasColumn('layanan_kesehatan', 'nik'));

        ['regency' => $regency] = $this->createTestRegionHierarchy();

        $admin = $this->authAs('admin');
        $operator = $this->authAs('operator');

        // Active facility
        $activeRes = $this->asActor($operator)->postJson('/api/kesehatan/facilities', [
            'name' => 'RSUD Uji Layanan Aktif',
            'type' => 'RS',
            'address' => 'Jl. Kesehatan Uji No. 1',
            'status_aktif' => true,
            'location' => $this->pointPayload(95.33, 5.55),
            'regency_id' => $regency->id,
        ]);
        $activeRes->assertStatus(201);
        $activeId = (int) $activeRes->json('data.id');

        // Inactive facility
        $inactiveRes = $this->asActor($operator)->postJson('/api/kesehatan/facilities', [
            'name' => 'Klinik Nonaktif Uji',
            'type' => 'Klinik',
            'address' => 'Jl. Tutup Sementara No. 2',
            'status_aktif' => false,
            'location' => $this->pointPayload(95.34, 5.56),
            'regency_id' => $regency->id,
        ]);
        $inactiveRes->assertStatus(201)->assertJsonPath('data.status_aktif', false);
        $inactiveId = (int) $inactiveRes->json('data.id');

        // Creating active service under inactive facility rejected (422)
        $this->asActor($operator)->postJson('/api/kesehatan/services', [
            'health_facility_id' => $inactiveId,
            'kode_layanan' => 'IGD-01',
            'jenis_layanan' => 'Instalasi Gawat Darurat',
            'status_aktif' => true,
        ])->assertStatus(422);

        // Creating service under active facility succeeds
        $svcRes = $this->asActor($operator)->postJson('/api/kesehatan/services', [
            'health_facility_id' => $activeId,
            'kode_layanan' => 'POLI-UMUM',
            'jenis_layanan' => 'Poli Umum',
            'status_aktif' => true,
        ]);
        $svcRes->assertStatus(201)->assertJsonPath('data.kode_layanan', 'POLI-UMUM');

        // Duplicate kode_layanan on same facility rejected (422)
        $this->asActor($operator)->postJson('/api/kesehatan/services', [
            'health_facility_id' => $activeId,
            'kode_layanan' => 'POLI-UMUM',
            'jenis_layanan' => 'Duplikat',
        ])->assertStatus(422);

        // Region & search filtering
        $filterRes = $this->asActor($operator)
            ->getJson('/api/kesehatan/services?regency_code=11.98&search=Poli&per_page=5');
        $filterRes->assertStatus(200)
            ->assertJsonPath('meta.total', 1);

        // Facility delete blocked (409) when it still has services
        $this->asActor($admin)
            ->deleteJson("/api/kesehatan/facilities/{$activeId}")
            ->assertStatus(409);

        // Audit log check
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sector.kesehatan.service_create',
        ]);
    }

    public function test_farmers_encrypted_pii_redacted_audit_rbac_and_anonymized_exports(): void
    {
        $this->assertFalse(Schema::hasColumn('data_petani', 'luas_lahan'));

        ['regency' => $regency] = $this->createTestRegionHierarchy();

        $admin = $this->authAs('admin');
        $operator = $this->authAs('operator');
        $agency = Agency::query()->create([
            'kode_kantor' => 'INST-PTN-' . $regency->id,
            'nama_kantor' => 'Dinas Pertanian ' . $regency->nama_kabupaten_kota,
            'regency_id' => $regency->id,
            'status_aktif' => true,
        ]);
        AgencyMember::query()->create([
            'id_kantor' => $agency->id,
            'id_user' => $operator['user']->id,
            'jabatan' => 'Operator Pertanian',
            'status_keanggotaan' => 'aktif',
            'is_primary' => true,
        ]);
        $analis = $this->authAs('analis');
        $user = $this->authAs('user');
        $adminMl = $this->authAs('admin_ml');

        // Operator creates agricultural land & farmer linked to it
        $landRes = $this->asActor($operator)->postJson('/api/pertanian/lands', [
            'owner_name' => 'Rahasia Pemilik Lahan',
            'commodity' => 'Padi Sawah',
            'area_size' => 3.25,
            'location' => $this->multiPolygonPayload(),
            'regency_id' => $regency->id,
        ]);
        $landRes->assertStatus(201);
        $landId = (int) $landRes->json('data.id');

        $farmerRes = $this->asActor($operator)->postJson('/api/pertanian/petani', [
            'kode_petani' => 'PTN-TST-001',
            'nama_petani' => 'Teuku Ahmad Rahasia',
            'kelompok_tani' => '=SUM(A1:A2)',
            'status' => 'aktif',
            'catatan_terbatas' => 'Verifikasi KTP lapangan selesai',
            'regency_id' => $regency->id,
            'agricultural_land_ids' => [$landId],
        ]);
        $farmerRes->assertStatus(201)
            ->assertJsonPath('data.kode_petani', 'PTN-TST-001')
            ->assertJsonPath('data.lands_count', 1);
        $this->assertEqualsWithDelta(3.25, (float) $farmerRes->json('data.total_luas_lahan_ha'), 0.001);
        $farmerId = (int) $farmerRes->json('data.id');

        // Encrypted at rest: raw DB ciphertext must not equal plaintext name
        $rawEncrypted = DB::table('data_petani')->where('id', $farmerId)->value('nama_petani');
        $this->assertNotNull($rawEncrypted);
        $this->assertNotSame('Teuku Ahmad Rahasia', $rawEncrypted);

        // Audit log must redact nama_petani and catatan_terbatas
        $audit = AuditLog::query()
            ->where('action', 'sector.pertanian.farmer_create')
            ->where('auditable_id', $farmerId)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('[REDACTED]', $audit->changes['after']['nama_petani'] ?? null);
        $this->assertSame('[REDACTED]', $audit->changes['after']['catatan_terbatas'] ?? null);

        // RBAC matrix for petani:
        // - analis: summary OK (no PII), list/export 403
        $analisSummary = $this->asActor($analis)->getJson('/api/pertanian/petani/summary');
        $analisSummary->assertStatus(200)->assertJsonPath('data.total_petani', 1);
        $this->assertStringNotContainsString('Teuku Ahmad Rahasia', $analisSummary->getContent());

        $this->asActor($analis)->getJson('/api/pertanian/petani')->assertStatus(403);
        $this->asActor($analis)->postJson('/api/pertanian/petani/export')->assertStatus(403);

        // - user & admin_ml blocked completely
        $this->asActor($user)->getJson('/api/pertanian/petani/summary')->assertStatus(403);
        $this->asActor($adminMl)->getJson('/api/pertanian/petani/summary')->assertStatus(403);

        // - operator cannot delete
        $this->asActor($operator)->deleteJson("/api/pertanian/petani/{$farmerId}")->assertStatus(403);

        // Anonymized CSV export must not expose nama_petani and must neutralize formula cells
        $exportRes = $this->asActor($operator)->post('/api/pertanian/petani/export');
        $exportRes->assertStatus(200);
        $csvBody = $exportRes->streamedContent();
        $this->assertStringNotContainsString('nama_petani', $csvBody);
        $this->assertStringNotContainsString('Teuku Ahmad Rahasia', $csvBody);
        $this->assertStringContainsString("'=SUM(A1:A2)", $csvBody);

        // Public lands GeoJSON must never expose owner_name or nama_petani
        $geojsonRes = $this->getJson('/api/public/geojson/lands');
        $geojsonRes->assertStatus(200);
        $this->assertStringNotContainsString('Rahasia Pemilik Lahan', $geojsonRes->getContent());
        $this->assertStringNotContainsString('Teuku Ahmad Rahasia', $geojsonRes->getContent());

        // Admin delete resets land.farmer_id via nullOnDelete cleanly
        $this->asActor($admin)->deleteJson("/api/pertanian/petani/{$farmerId}")->assertStatus(200);
        $this->assertNull(AgriculturalLand::query()->find($landId)?->farmer_id);
    }

    public function test_annual_sector_metrics_five_domains_validation_and_ml_readiness(): void
    {
        ['regency' => $regency, 'district' => $district] = $this->createTestRegionHierarchy();

        $operator = $this->authAs('operator');
        $adminMl = $this->authAs('admin_ml');

        // 1. Kependudukan create + duplicate grain guard (422)
        $popRes = $this->asActor($operator)->postJson('/api/v1/annual-metrics/kependudukan', [
            'regency_id' => $regency->id,
            'district_id' => $district->id,
            'tahun' => 2026,
            'jumlah_penduduk' => 125000,
            'kepadatan_penduduk_per_km2' => 420.5,
            'sumber_data' => 'BPS Aceh Dalam Angka 2026',
            'is_verified' => true,
        ]);
        $popRes->assertStatus(201)
            ->assertJsonPath('data.kode_wilayah', '11.98.01');

        $this->asActor($operator)->postJson('/api/v1/annual-metrics/kependudukan', [
            'regency_id' => $regency->id,
            'district_id' => $district->id,
            'tahun' => 2026,
            'jumlah_penduduk' => 125500,
            'sumber_data' => 'Duplikat',
        ])->assertStatus(422);

        // 2. Pendidikan
        $this->asActor($operator)->postJson('/api/v1/annual-metrics/pendidikan', [
            'regency_id' => $regency->id,
            'tahun' => 2026,
            'jumlah_murid_sd' => 12000,
            'jumlah_murid_smp' => 6500,
            'jumlah_murid_sma' => 4300,
            'sumber_data' => 'Dapodik Aceh 2026',
            'is_verified' => true,
        ])->assertStatus(201);

        // 3. Kesehatan preserves null optional metrics without fabricating 0
        $healthRes = $this->asActor($operator)->postJson('/api/v1/annual-metrics/kesehatan', [
            'regency_id' => $regency->id,
            'tahun' => 2026,
            'jumlah_faskes' => 18,
            'jumlah_kasus_penyakit' => null,
            'kategori_risiko' => 'Sedang',
            'sumber_data' => 'Dinkes Aceh 2026',
        ]);
        $healthRes->assertStatus(201);
        $this->assertNull($healthRes->json('data.jumlah_kasus_penyakit'));

        // 4. Pertanian rejects zero/negative area and supports grain per commodity/season
        $this->asActor($operator)->postJson('/api/v1/annual-metrics/pertanian', [
            'regency_id' => $regency->id,
            'tahun' => 2026,
            'komoditas' => 'Padi',
            'luas_panen_ha' => 0,
            'produksi_ton' => 5000,
            'sumber_data' => 'Distanbun Aceh',
        ])->assertStatus(422);

        $this->asActor($operator)->postJson('/api/v1/annual-metrics/pertanian', [
            'regency_id' => $regency->id,
            'tahun' => 2026,
            'komoditas' => 'Padi',
            'musim_tanam' => 'Rendeng',
            'luas_panen_ha' => 1200,
            'produksi_ton' => 6600,
            'produktivitas' => 5.5,
            'sumber_data' => 'Distanbun Aceh 2026',
            'is_verified' => true,
        ])->assertStatus(201);

        // 5. Kebencanaan
        $this->asActor($operator)->postJson('/api/v1/annual-metrics/kebencanaan', [
            'regency_id' => $regency->id,
            'tahun' => 2026,
            'jenis_bencana' => 'Banjir',
            'jumlah_kejadian' => 4,
            'kejadian_terverifikasi' => 3,
            'warga_terdampak' => 450,
            'sumber_data' => 'BPBA Aceh 2026',
        ])->assertStatus(201);

        // 6. admin_ml can read metrics + ml-readiness, but cannot write
        $this->asActor($adminMl)
            ->getJson('/api/v1/annual-metrics/pertanian?search=Padi&per_page=5')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1);

        $this->asActor($adminMl)
            ->getJson('/api/v1/annual-metrics/pertanian/ml-readiness')
            ->assertStatus(200)
            ->assertJsonPath('data.sector', 'pertanian');

        $this->asActor($adminMl)->postJson('/api/v1/annual-metrics/kependudukan', [
            'regency_id' => $regency->id,
            'tahun' => 2027,
            'jumlah_penduduk' => 1000,
            'sumber_data' => 'Blocked',
        ])->assertStatus(403);
    }
}
