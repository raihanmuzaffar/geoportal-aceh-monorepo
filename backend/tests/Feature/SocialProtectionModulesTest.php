<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\AuditLog;
use App\Models\District;
use App\Models\Province;
use App\Models\Regency;
use App\Models\User;
use App\Models\Village;
use App\Services\SensitiveDataCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialProtectionModulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pengujian modul Tahap 4 memerlukan PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame(
            'geoportal_test',
            DB::connection()->getDatabaseName(),
            'Pengujian modul Tahap 4 wajib berjalan di geoportal_test.',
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
        $token = $user->createToken("tahap4-test-{$role}")->plainTextToken;

        return [
            'user' => $user,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ];
    }

    /**
     * @param  array{user: User, headers: array<string, string>}  $actor
     */
    private function asActor(array $actor): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($actor['headers']);
    }

    /**
     * @return array{province: Province, regencyA: Regency, regencyB: Regency, districtA: District, villageA: Village}
     */
    private function seedTwoRegencies(): array
    {
        $province = Province::query()->firstOrCreate(
            ['kode_provinsi' => '11'],
            ['nama_provinsi' => 'ACEH'],
        );

        $regencyA = Regency::query()->create([
            'province_id' => $province->id,
            'kode_kabupaten_kota' => '11.91',
            'nama_kabupaten_kota' => 'Kabupaten Uji Alpha',
            'tipe_wilayah' => 'Kabupaten',
        ]);

        $districtA = District::query()->create([
            'regency_id' => $regencyA->id,
            'kode_kecamatan' => '11.91.01',
            'nama_kecamatan' => 'Kecamatan Uji Alpha',
            'kode_bps' => '119101',
        ]);

        $villageA = Village::query()->create([
            'district_id' => $districtA->id,
            'kode_kelurahan_desa' => '11.91.01.0001',
            'nama_kelurahan_desa' => 'Gampong Uji Alpha',
            'tipe' => 'Gampong',
        ]);

        $regencyB = Regency::query()->create([
            'province_id' => $province->id,
            'kode_kabupaten_kota' => '11.92',
            'nama_kabupaten_kota' => 'Kabupaten Uji Beta',
            'tipe_wilayah' => 'Kabupaten',
        ]);

        return compact('province', 'regencyA', 'regencyB', 'districtA', 'villageA');
    }

    private function assignOperatorToRegency(User $operator, Regency $regency): void
    {
        $agency = Agency::query()->create([
            'kode_kantor' => 'INST-OP-' . $regency->id,
            'nama_kantor' => 'Dinas Uji ' . $regency->nama_kabupaten_kota,
            'regency_id' => $regency->id,
            'status_aktif' => true,
        ]);

        AgencyMember::query()->create([
            'id_kantor' => $agency->id,
            'id_user' => $operator->id,
            'jabatan' => 'Operator Pendataan',
            'status_keanggotaan' => 'aktif',
            'is_primary' => true,
        ]);
    }

    public function test_tahap4_schema_spatial_srid_and_constraints_exist(): void
    {
        foreach ([
            'individu',
            'keluarga',
            'anggota_keluarga',
            'rumah',
            'hunian_keluarga',
            'aset_keluarga',
            'detail_aset',
            'jenis_bantuan',
            'program_bantuan',
            'bantuan_sosial',
            'penyaluran_bantuan',
            'riwayat_status_bantuan',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} wajib tersedia di geoportal_test.");
        }

        $srid = DB::table('geometry_columns')
            ->where('f_table_name', 'rumah')
            ->where('f_geometry_column', 'location')
            ->value('srid');
        $this->assertSame(4326, (int) $srid);
    }

    public function test_encryption_hmac_lookup_resource_masking_audit_redaction_and_export(): void
    {
        ['regencyA' => $regA, 'districtA' => $distA, 'villageA' => $vilA] = $this->seedTwoRegencies();

        $admin = $this->authAs('admin');
        $operatorA = $this->authAs('operator');
        $this->assignOperatorToRegency($operatorA['user'], $regA);

        // Synthetic test identifier clearly marked as non-production fixture
        $syntheticNik = '9999000011112222';
        $cipher = app(SensitiveDataCipher::class);
        $this->assertNotSame(hash('sha256', $syntheticNik), $cipher->hmacLookup('nik', $syntheticNik));

        // 1. Create individual with synthetic PII + formula-like pekerjan to verify CSV neutralization
        $createRes = $this->asActor($operatorA)->postJson('/api/v1/individu', [
            'kode_individu' => 'IND-SYNTH-001',
            'nik' => $syntheticNik,
            'nama_lengkap' => 'Fulan Uji Fiktif',
            'jenis_kelamin' => 'L',
            'tempat_lahir' => 'Banda Aceh Uji',
            'tanggal_lahir' => '1992-05-14',
            'status_perkawinan' => 'Kawin',
            'pekerjaan' => '=CMD|calc',
            'pendidikan_terakhir' => 'SMA',
            'alamat_ktp' => 'Jl. Rahasia KTP No. 99',
            'tanggal_pendataan' => '2026-12-01',
            'sumber_data' => 'Uji Integrasi Tahap 4',
            'regency_id' => $regA->id,
            'district_id' => $distA->id,
            'village_id' => $vilA->id,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.kode_individu', 'IND-SYNTH-001')
            ->assertJsonPath('data.has_nik', true)
            ->assertJsonPath('data.nik_masked', '************2222');
        $indId = (int) $createRes->json('data.id');

        // Duplicate NIK rejected via keyed HMAC
        $this->asActor($operatorA)->postJson('/api/v1/individu', [
            'kode_individu' => 'IND-SYNTH-DUP',
            'nik' => $syntheticNik,
            'nama_lengkap' => 'Duplikat NIK',
            'jenis_kelamin' => 'P',
            'tanggal_pendataan' => '2026-12-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
        ])->assertStatus(422);

        // 2. Database stores encrypted ciphertext, never plaintext
        $rawRow = DB::table('individu')->where('id', $indId)->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame($syntheticNik, $rawRow->nik_encrypted);
        $this->assertNotSame('Fulan Uji Fiktif', $rawRow->nama_lengkap);
        $this->assertNotSame('Jl. Rahasia KTP No. 99', $rawRow->alamat_ktp_encrypted);
        $this->assertSame($cipher->hmacLookup('nik', $syntheticNik), $rawRow->nik_hmac);

        // 3. List endpoint masks/withholds full DOB, birthplace, KTP address, and raw NIK
        $listRes = $this->asActor($operatorA)->getJson('/api/v1/individu?search=' . $syntheticNik);
        $listRes->assertStatus(200)->assertJsonPath('meta.total', 1);
        $this->assertNull($listRes->json('data.0.tanggal_lahir'));
        $this->assertNull($listRes->json('data.0.alamat_ktp'));
        $this->assertStringNotContainsString($syntheticNik, $listRes->getContent());

        // 4. GET remains read-only and masked; explicit POST sensitive-detail logs read_sensitive
        $auditCountBeforeGet = AuditLog::query()->count();
        $getRes = $this->asActor($operatorA)->getJson("/api/v1/individu/{$indId}?include_sensitive_detail=1")
            ->assertStatus(200);
        $this->assertNull($getRes->json('data.alamat_ktp'));
        $this->assertSame($auditCountBeforeGet, AuditLog::query()->count());

        $this->asActor($operatorA)->postJson("/api/v1/individu/{$indId}/sensitive-detail")
            ->assertStatus(200)
            ->assertJsonPath('data.alamat_ktp', 'Jl. Rahasia KTP No. 99');

        // 5. Audit logs redact PII and are visible ONLY to admin (isolated from admin_ml)
        $auditCreate = AuditLog::query()
            ->where('action', 'resident.individu.create')
            ->where('auditable_id', $indId)
            ->first();
        $this->assertNotNull($auditCreate);
        $this->assertSame('[REDACTED]', $auditCreate->changes['after']['nik_encrypted'] ?? null);
        $this->assertSame('[REDACTED]', $auditCreate->changes['after']['nama_lengkap'] ?? null);
        $this->assertSame('[REDACTED]', $auditCreate->changes['after']['alamat_ktp_encrypted'] ?? null);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'resident.individu.read_sensitive',
            'auditable_id' => $indId,
        ]);

        // 6. Anonymized CSV export (explicit POST) omits NIK/name/address and neutralizes formula cells
        $exportRes = $this->asActor($operatorA)->post('/api/v1/individu/export');
        $exportRes->assertStatus(200);
        $csv = $exportRes->streamedContent();
        $this->assertStringNotContainsString($syntheticNik, $csv);
        $this->assertStringNotContainsString('Fulan Uji Fiktif', $csv);
        $this->assertStringNotContainsString('Jl. Rahasia KTP', $csv);
        $this->assertStringContainsString("'=CMD|calc", $csv);

        $this->asActor($admin)->getJson('/api/v1/resident-audit-logs?module=individu')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 3);
    }

    public function test_family_transfer_house_occupancy_history_assets_and_bansos_lifecycle(): void
    {
        ['regencyA' => $regA, 'districtA' => $distA] = $this->seedTwoRegencies();

        $admin = $this->authAs('admin');
        $operator = $this->authAs('operator');
        $this->assignOperatorToRegency($operator['user'], $regA);

        // Create 3 individuals
        $head1 = (int) $this->asActor($operator)->postJson('/api/v1/individu', [
            'kode_individu' => 'IND-H1',
            'nama_lengkap' => 'Kepala Satu',
            'jenis_kelamin' => 'L',
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
            'district_id' => $distA->id,
        ])->assertStatus(201)->json('data.id');

        $head2 = (int) $this->asActor($operator)->postJson('/api/v1/individu', [
            'kode_individu' => 'IND-H2',
            'nama_lengkap' => 'Kepala Dua',
            'jenis_kelamin' => 'P',
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
            'district_id' => $distA->id,
        ])->assertStatus(201)->json('data.id');

        $child = (int) $this->asActor($operator)->postJson('/api/v1/individu', [
            'kode_individu' => 'IND-C1',
            'nama_lengkap' => 'Anggota Anak',
            'jenis_kelamin' => 'L',
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
            'district_id' => $distA->id,
        ])->assertStatus(201)->json('data.id');

        // Create two families
        $fam1 = (int) $this->asActor($operator)->postJson('/api/v1/keluarga', [
            'kode_keluarga' => 'KEL-001',
            'kepala_keluarga_id' => $head1,
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
            'district_id' => $distA->id,
        ])->assertStatus(201)->json('data.id');

        $fam2 = (int) $this->asActor($operator)->postJson('/api/v1/keluarga', [
            'kode_keluarga' => 'KEL-002',
            'kepala_keluarga_id' => $head2,
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
            'district_id' => $distA->id,
        ])->assertStatus(201)->json('data.id');

        // Add child to fam1, block duplicate active add on fam2, then transfer cleanly preserving history
        $this->asActor($operator)->postJson("/api/v1/keluarga/{$fam1}/members", [
            'individu_id' => $child,
            'hubungan_kepala_keluarga' => 'Anak',
            'started_at' => '2026-10-02',
        ])->assertStatus(201);

        $this->asActor($operator)->postJson("/api/v1/keluarga/{$fam2}/members", [
            'individu_id' => $child,
            'hubungan_kepala_keluarga' => 'Famili Lain',
            'started_at' => '2026-10-05',
        ])->assertStatus(422);

        $this->asActor($operator)->postJson("/api/v1/keluarga/{$fam2}/transfer-member", [
            'individu_id' => $child,
            'hubungan_kepala_keluarga' => 'Famili Lain',
            'effective_date' => '2026-10-10',
            'alasan_perubahan' => 'Pindah ikut wali',
        ])->assertStatus(201);

        // History preserved: 2 rows for child (1 ended in fam1, 1 active in fam2)
        $this->assertSame(2, DB::table('anggota_keluarga')->where('individu_id', $child)->count());
        $this->assertSame(1, DB::table('anggota_keluarga')->where('individu_id', $child)->where('status_aktif', true)->count());

        // House A -> House B occupancy migration preserves history + blocks delete of occupied house
        $house1 = (int) $this->asActor($operator)->postJson('/api/v1/rumah', [
            'kode_rumah' => 'RMH-001',
            'alamat_lengkap' => 'Alamat Rahasia Rumah 1',
            'latitude' => 5.55,
            'longitude' => 95.32,
            'status_kepemilikan' => 'Milik Sendiri',
            'kondisi_bangunan' => 'Layak Huni',
            'jenis_bangunan' => 'Permanen',
            'sumber_air_layak' => true,
            'sanitasi_layak' => true,
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
        ])->assertStatus(201)->json('data.id');

        $house2 = (int) $this->asActor($operator)->postJson('/api/v1/rumah', [
            'kode_rumah' => 'RMH-002',
            'alamat_lengkap' => 'Alamat Rahasia Rumah 2',
            'status_kepemilikan' => 'Kontrak/Sewa',
            'kondisi_bangunan' => 'Rusak Ringan',
            'jenis_bangunan' => 'Semi Permanen',
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
        ])->assertStatus(201)->json('data.id');

        $this->asActor($operator)->postJson("/api/v1/rumah/{$house1}/occupancies", [
            'keluarga_id' => $fam1,
            'started_at' => '2026-10-01',
        ])->assertStatus(201);

        $this->asActor($admin)->deleteJson("/api/v1/rumah/{$house1}")->assertStatus(409);

        $this->asActor($operator)->postJson("/api/v1/rumah/{$house2}/occupancies", [
            'keluarga_id' => $fam1,
            'started_at' => '2026-11-01',
            'catatan_kepindahan' => 'Pindah rumah kontrakan',
        ])->assertStatus(201);

        $this->assertSame(2, DB::table('hunian_keluarga')->where('keluarga_id', $fam1)->count());
        $this->assertSame(1, DB::table('hunian_keluarga')->where('keluarga_id', $fam1)->where('status_hunian', 'aktif')->count());

        // Assets: nullable nilai_estimasi + detail_aset history + delete guard on family
        $assetId = (int) $this->asActor($operator)->postJson('/api/v1/aset-keluarga', [
            'keluarga_id' => $fam1,
            'kode_aset' => 'AST-001',
            'nama_aset' => 'Sepeda Motor Usaha',
            'kategori' => 'Kendaraan',
            'jumlah' => 1,
            'nilai_estimasi' => null,
            'status_kepemilikan' => 'Milik Sendiri',
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
        ])->assertStatus(201)->assertJsonPath('data.has_nilai_estimasi', false)->json('data.id');

        $this->asActor($operator)->postJson("/api/v1/aset-keluarga/{$assetId}/details", [
            'jenis_perubahan' => 'pembaruan_nilai',
            'spesifikasi_ringkas' => 'Penilaian tahunan',
            'nilai_sesudah' => 8500000,
            'tanggal_pencatatan' => '2026-11-15',
            'sumber_data' => 'Uji',
        ])->assertStatus(201);

        $this->asActor($admin)->deleteJson("/api/v1/keluarga/{$fam1}")->assertStatus(409);

        // Social Assistance: Master -> Program -> Recipient -> Admin Verify -> Disbursement
        $typeId = (int) $this->asActor($admin)->postJson('/api/v1/bantuan-sosial/types', [
            'kode_jenis' => 'BS-SEMBAKO',
            'nama_jenis' => 'Bantuan Pangan Non Tunai Uji',
            'kategori_bantuan' => 'Pangan/Sembako',
        ])->assertStatus(201)->json('data.id');

        $programId = (int) $this->asActor($admin)->postJson('/api/v1/bantuan-sosial/programs', [
            'kode_program' => 'PRG-2026-01',
            'jenis_bantuan_id' => $typeId,
            'nama_program' => 'Bantuan Pangan Uji 2026',
            'periode_program' => '2026',
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
            'sumber_data' => 'Dinsos Uji',
        ])->assertStatus(201)->json('data.id');

        $recId = (int) $this->asActor($operator)->postJson('/api/v1/bantuan-sosial/recipients', [
            'program_bantuan_id' => $programId,
            'periode_penyaluran' => '2026-Q4',
            'keluarga_id' => $fam1,
            'tanggal_pengajuan' => '2026-11-01',
            'sumber_data' => 'Musyawarah Gampong',
        ])->assertStatus(201)->json('data.id');

        // Duplicate recipient on same program + periode rejected (422)
        $this->asActor($operator)->postJson('/api/v1/bantuan-sosial/recipients', [
            'program_bantuan_id' => $programId,
            'periode_penyaluran' => '2026-Q4',
            'keluarga_id' => $fam1,
            'tanggal_pengajuan' => '2026-11-02',
            'sumber_data' => 'Duplikat',
        ])->assertStatus(422);

        // Disbursement blocked while status is 'diajukan'
        $this->asActor($operator)->postJson("/api/v1/bantuan-sosial/recipients/{$recId}/disbursements", [
            'kode_penyaluran' => 'DISB-EARLY',
            'tanggal_penyaluran' => '2026-11-10',
            'sumber_data' => 'Uji',
        ])->assertStatus(422);

        // Operator blocked from verify (403); admin approves (200)
        $this->asActor($operator)->patchJson("/api/v1/bantuan-sosial/recipients/{$recId}/verify", [
            'status_verifikasi' => 'ditetapkan',
        ])->assertStatus(403);

        $this->asActor($admin)->patchJson("/api/v1/bantuan-sosial/recipients/{$recId}/verify", [
            'status_verifikasi' => 'ditetapkan',
            'alasan' => 'Lolos verifikasi administratif',
        ])->assertStatus(200)->assertJsonPath('data.status_verifikasi', 'ditetapkan');

        // Disbursement succeeds after verification
        $this->asActor($operator)->postJson("/api/v1/bantuan-sosial/recipients/{$recId}/disbursements", [
            'kode_penyaluran' => 'DISB-2026-001',
            'tanggal_penyaluran' => '2026-11-20',
            'tahap_ke' => 1,
            'bentuk_bantuan' => 'Paket Pangan 20kg',
            'sumber_data' => 'Penyalur Resmi',
        ])->assertStatus(201);
    }

    public function test_rbac_idor_operator_scoping_suppression_threshold_and_public_ml_privacy(): void
    {
        ['regencyA' => $regA, 'regencyB' => $regB] = $this->seedTwoRegencies();

        $admin = $this->authAs('admin');
        $operatorA = $this->authAs('operator');
        $unassignedOp = $this->authAs('operator');
        $analis = $this->authAs('analis');
        $user = $this->authAs('user');
        $adminMl = $this->authAs('admin_ml');

        $this->assignOperatorToRegency($operatorA['user'], $regA);

        // 1. Seed 5 individuals & 5 houses in regA (passes K=5), and 2 individuals in regB (suppressed <5)
        for ($i = 1; $i <= 5; $i++) {
            $this->asActor($admin)->postJson('/api/v1/individu', [
                'kode_individu' => "IND-REGA-{$i}",
                'nama_lengkap' => "Warga Alpha {$i}",
                'jenis_kelamin' => $i % 2 === 0 ? 'P' : 'L',
                'tahun_lahir' => 1990,
                'tanggal_pendataan' => '2026-10-01',
                'sumber_data' => 'Uji',
                'regency_id' => $regA->id,
            ])->assertStatus(201);

            $this->asActor($admin)->postJson('/api/v1/rumah', [
                'kode_rumah' => "RMH-REGA-{$i}",
                'alamat_lengkap' => "Alamat Alpha {$i}",
                'status_kepemilikan' => 'Milik Sendiri',
                'kondisi_bangunan' => 'Layak Huni',
                'jenis_bangunan' => 'Permanen',
                'sumber_air_layak' => true,
                'sanitasi_layak' => true,
                'tanggal_pendataan' => '2026-10-01',
                'sumber_data' => 'Uji',
                'regency_id' => $regA->id,
            ])->assertStatus(201);
        }

        $indB = 0;
        for ($i = 1; $i <= 2; $i++) {
            $indB = (int) $this->asActor($admin)->postJson('/api/v1/individu', [
                'kode_individu' => "IND-REGB-{$i}",
                'nama_lengkap' => "Warga Rahasia Beta {$i}",
                'jenis_kelamin' => 'L',
                'tahun_lahir' => 1985,
                'tanggal_pendataan' => '2026-10-01',
                'sumber_data' => 'Uji',
                'regency_id' => $regB->id,
            ])->assertStatus(201)->json('data.id');
        }

        // 2. Guest gets 401
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/v1/individu')->assertStatus(401);
        $this->getJson('/api/v1/social-analytics/summary')->assertStatus(401);

        // 3. Operator without agency scope gets 403
        $this->asActor($unassignedOp)->getJson('/api/v1/individu')->assertStatus(403);

        // 4. Operator A blocked from reading/creating regB records (GET 403 does not mutate audit_logs; POST logs access_denied)
        $deniedBeforeGet = AuditLog::query()->where('action', 'resident.individu.access_denied')->count();
        $this->asActor($operatorA)->getJson("/api/v1/individu/{$indB}")->assertStatus(403);
        $this->assertSame($deniedBeforeGet, AuditLog::query()->where('action', 'resident.individu.access_denied')->count());
        $this->asActor($operatorA)->postJson('/api/v1/individu', [
            'kode_individu' => 'IND-OUT-SCOPE',
            'nama_lengkap' => 'Blocked',
            'jenis_kelamin' => 'L',
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regB->id,
        ])->assertStatus(403);
        $this->assertDatabaseHas('audit_logs', ['action' => 'resident.individu.access_denied']);

        // 5. Operator A only lists regA (5 rows), not regB
        $this->asActor($operatorA)->getJson('/api/v1/individu')->assertStatus(200)->assertJsonPath('meta.total', 5);

        // 6. Role boundaries: analis & admin_ml & user blocked from resident PII
        foreach ([$analis, $user, $adminMl] as $actor) {
            $this->asActor($actor)->getJson('/api/v1/individu')->assertStatus(403);
            $this->asActor($actor)->getJson('/api/v1/keluarga')->assertStatus(403);
            $this->asActor($actor)->getJson('/api/v1/rumah')->assertStatus(403);
            $this->asActor($actor)->getJson('/api/v1/aset-keluarga')->assertStatus(403);
            $this->asActor($actor)->getJson('/api/v1/bantuan-sosial/recipients')->assertStatus(403);
            $this->asActor($actor)->getJson('/api/v1/resident-audit-logs')->assertStatus(403);
        }

        // User also blocked from social summary; admin_ml ML audit logs exclude resident.*
        $this->asActor($user)->getJson('/api/v1/social-analytics/summary')->assertStatus(403);
        $mlAuditContent = $this->asActor($adminMl)->getJson('/api/v1/audit-logs')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('resident.individu', $mlAuditContent);

        // 7. Analis reads anonymized summary with small-cell suppression K=5
        $sumRes = $this->asActor($analis)->getJson('/api/v1/social-analytics/summary')->assertStatus(200);
        $breakdown = collect($sumRes->json('data.regional_breakdown'));
        $rowA = $breakdown->firstWhere('kode_kabupaten_kota', '11.91');
        $rowB = $breakdown->firstWhere('kode_kabupaten_kota', '11.92');

        $this->assertFalse($rowA['individu']['suppressed']);
        $this->assertSame(5, $rowA['individu']['count']);
        $this->assertSame(100.0, (float) $rowA['indeks_sanitasi_persen']);

        // Small cell in regencyB (count=2 < 5) must be suppressed cleanly!
        $this->assertTrue($rowB['individu']['suppressed']);
        $this->assertNull($rowB['individu']['count']);
        $this->assertStringNotContainsString('Warga Rahasia Beta', $sumRes->getContent());

        // 8. Admin ML can read anonymous ML readiness without any PII
        $mlRes = $this->asActor($adminMl)->getJson('/api/v1/social-analytics/ml-readiness')->assertStatus(200);
        $mlRes->assertJsonPath('data.pii_stripped', true)
            ->assertJsonPath('data.auto_training_enabled', false)
            ->assertJsonPath('data.auto_assistance_eligibility', false)
            ->assertJsonPath('data.total_regencies_eligible', 1)
            ->assertJsonPath('data.total_regencies_suppressed', 1);
        $this->assertStringNotContainsString('Warga Alpha', $mlRes->getContent());

        // 9. Public endpoints (home summary + 6 GeoJSON layers) contain zero Tahap 4 PII/houses
        $homeContent = $this->getJson('/api/public/home-summary')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('Warga Rahasia Beta', $homeContent);
        $this->assertStringNotContainsString('RMH-REGA-1', $homeContent);
        foreach (['schools', 'facilities', 'populations', 'lands', 'incidents', 'zones'] as $layer) {
            $geo = $this->getJson("/api/public/geojson/{$layer}")->assertStatus(200)->getContent();
            $this->assertStringNotContainsString('Alamat Alpha', $geo);
            $this->assertStringNotContainsString('Warga Rahasia Beta', $geo);
        }
    }

    public function test_complementary_suppression_blocks_gender_and_sanitation_reconstruction(): void
    {
        ['regencyA' => $regA] = $this->seedTwoRegencies();

        $admin = $this->authAs('admin');
        $analis = $this->authAs('analis');

        // 5 males + 1 female = 6 total (female=1 < 5 -> complementary suppression must hide BOTH male & female)
        for ($i = 1; $i <= 5; $i++) {
            $this->asActor($admin)->postJson('/api/v1/individu', [
                'kode_individu' => "IND-COMP-M{$i}",
                'nama_lengkap' => "Pria Uji {$i}",
                'jenis_kelamin' => 'L',
                'tahun_lahir' => 1990,
                'tanggal_pendataan' => '2026-10-01',
                'sumber_data' => 'Uji',
                'regency_id' => $regA->id,
            ])->assertStatus(201);
        }
        $this->asActor($admin)->postJson('/api/v1/individu', [
            'kode_individu' => 'IND-COMP-F1',
            'nama_lengkap' => 'Wanita Tunggal Uji',
            'jenis_kelamin' => 'P',
            'tahun_lahir' => 1990,
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
        ])->assertStatus(201);

        // 5 compliant houses + 1 non-compliant house = 6 total (non-compliant = 1 -> sanitation % must be null)
        for ($i = 1; $i <= 5; $i++) {
            $this->asActor($admin)->postJson('/api/v1/rumah', [
                'kode_rumah' => "RMH-COMP-OK{$i}",
                'alamat_lengkap' => "Alamat Layak {$i}",
                'status_kepemilikan' => 'Milik Sendiri',
                'kondisi_bangunan' => 'Layak Huni',
                'jenis_bangunan' => 'Permanen',
                'sumber_air_layak' => true,
                'sanitasi_layak' => true,
                'tanggal_pendataan' => '2026-10-01',
                'sumber_data' => 'Uji',
                'regency_id' => $regA->id,
            ])->assertStatus(201);
        }
        $this->asActor($admin)->postJson('/api/v1/rumah', [
            'kode_rumah' => 'RMH-COMP-BAD1',
            'alamat_lengkap' => 'Alamat Belum Layak',
            'status_kepemilikan' => 'Milik Sendiri',
            'kondisi_bangunan' => 'Rusak Berat',
            'jenis_bangunan' => 'Non Permanen',
            'sumber_air_layak' => false,
            'sanitasi_layak' => false,
            'tanggal_pendataan' => '2026-10-01',
            'sumber_data' => 'Uji',
            'regency_id' => $regA->id,
        ])->assertStatus(201);

        $summary = $this->asActor($analis)
            ->getJson('/api/v1/social-analytics/summary?regency_code=11.91')
            ->assertStatus(200);

        $summary->assertJsonPath('data.demography.total_individu.count', 6)
            ->assertJsonPath('data.demography.perempuan.suppressed', true)
            ->assertJsonPath('data.demography.laki_laki.suppressed', true);
        $this->assertNull($summary->json('data.demography.laki_laki.count'));
        $this->assertNull($summary->json('data.families_and_housing.indeks_sanitasi_persen'));
    }
}
