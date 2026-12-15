<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminBirthdatePasswordSyncTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $studentDefault;

    protected User $studentCustom;

    protected User $studentSecondTable;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $studentRole = Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'username' => 'admin',
            'email' => 'admin@smkn1bangsri.sch.id',
            'password' => Hash::make('AdminSecret2026!'),
        ]);
        $this->admin->assignRole($adminRole);

        $this->studentDefault = User::factory()->create([
            'role' => 'student',
            'name' => 'ABDULLOH FADHOL',
            'external_id' => '5085',
            'username' => '5085',
            'email' => '5085@smkn1bangsri.sch.id',
            'password' => Hash::make('password'),
            'must_change_password' => false,
            'status' => 'active',
        ]);
        $this->studentDefault->assignRole($studentRole);

        $this->studentCustom = User::factory()->create([
            'role' => 'student',
            'name' => 'AHMAD ROUF',
            'external_id' => '5086',
            'username' => '5086',
            'email' => '5086@smkn1bangsri.sch.id',
            'password' => Hash::make('SandiPribadiSiswa99'),
            'must_change_password' => false,
            'status' => 'active',
        ]);
        $this->studentCustom->assignRole($studentRole);

        $this->studentSecondTable = User::factory()->create([
            'role' => 'student',
            'name' => 'NAYSILLA ZAHRA MUTIARA',
            'external_id' => '5073',
            'username' => '5073',
            'email' => '5073@smkn1bangsri.sch.id',
            'password' => Hash::make('password'),
            'must_change_password' => false,
            'status' => 'active',
        ]);
        $this->studentSecondTable->assignRole($studentRole);
    }

    public function test_admin_can_download_birthdate_password_csv_template(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('admin.users.birthdate-password-template'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('NIS,Nama,Tgl.Lahir', $response->getContent());
    }

    public function test_admin_can_sync_passwords_from_raw_school_csv_with_multiple_tables_and_multiline_cells(): void
    {
        $csvContent = implode("\n", [
            ',,,,,,,',
            'Jurusan,,,,,,,',
            'No,NIS,No Formulir,Nama,Agama,Kelamin,Tmp.Lahir,Tgl.Lahir',
            '1,5085,,ABDULLOH FADHOL,ISLAM,LAKI-LAKI,JEPARA,2009-11-12',
            '2,5086,,AHMAD ROUF,ISLAM,LAKI-LAKI,JEPARA,2009-09-29',
            '18,5102,,MUHAMMAD DWI IRSYADUL IBAD,ISLAM,LAKI-LAKI,JEPARA,2009-11-19',
            ',,,,,,,,,',
            'Jurusan,Pengembangan Perangkat Lunak dan Gim,,,,,,,,',
            'No,No Daftar,NIS,Nama,Tgl.Lahir,Alamat Lengkap',
            "25,483102480028568,5073,NAYSILLA ZAHRA MUTIARA,2010-01-29,\"Sinanggul, RT.024 RW.004\nDesa Sinanggul - Kec. Mlonggo\"",
            ',,Laki-Laki,Perempuan,,',
            ',,0,0,,',
            ',,Jumlah,0,,',
        ]);

        $file = UploadedFile::fake()->createWithContent('data_siswa.csv', $csvContent);

        $response = $this->actingAs($this->admin)
            ->post(route('admin.users.sync-birthdate-passwords'), [
                'file' => $file,
                'date_format' => 'd/m/Y',
                'only_default_password' => '1',
                'force_change_password' => '1',
                'sync_downstream' => '0',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('birthdate_sync_result');

        $result = session('birthdate_sync_result');
        $this->assertTrue($result['success']);
        $this->assertEquals(2, $result['updated']);
        $this->assertEquals(1, $result['skipped_custom']);
        $this->assertEquals(1, $result['not_found_total']);
        $this->assertEquals('5102', $result['not_found'][0]['nis']);

        // Student 5085 updated to DD/MM/YYYY (12/11/2009)
        $this->studentDefault->refresh();
        $this->assertTrue(Hash::check('12/11/2009', $this->studentDefault->password));
        $this->assertTrue($this->studentDefault->must_change_password);

        // Student 5073 from second table with multi-line address updated to 29/01/2010
        $this->studentSecondTable->refresh();
        $this->assertTrue(Hash::check('29/01/2010', $this->studentSecondTable->password));
        $this->assertTrue($this->studentSecondTable->must_change_password);

        // Student 5086 with custom password was protected and untouched
        $this->studentCustom->refresh();
        $this->assertTrue(Hash::check('SandiPribadiSiswa99', $this->studentCustom->password));
        $this->assertFalse($this->studentCustom->must_change_password);

        // Audit log recorded
        $this->assertDatabaseHas('audit_logs', [
            'activity' => 'users_password_synced_from_birthdate_csv',
        ]);
    }

    public function test_student_can_login_with_nis_and_birthdate_password(): void
    {
        $csvContent = "NIS,Nama,Tgl.Lahir\n5085,ABDULLOH FADHOL,2009-11-12\n";
        $file = UploadedFile::fake()->createWithContent('siswa.csv', $csvContent);

        $this->actingAs($this->admin)
            ->post(route('admin.users.sync-birthdate-passwords'), [
                'file' => $file,
                'date_format' => 'd/m/Y',
                'only_default_password' => '1',
                'force_change_password' => '0',
                'sync_downstream' => '0',
            ]);

        auth()->logout();

        $loginResponse = $this->post(route('login'), [
            'account_type' => 'siswa',
            'nis' => '5085',
            'password' => '12/11/2009',
        ]);

        $this->assertAuthenticatedAs($this->studentDefault);
        $loginResponse->assertRedirect();
    }

    public function test_bulk_sync_never_overwrites_admin_account(): void
    {
        $csvContent = "NIS,Nama,Tgl.Lahir\nadmin,Administrator,2000-01-01\n";
        $file = UploadedFile::fake()->createWithContent('admin.csv', $csvContent);

        $this->actingAs($this->admin)
            ->post(route('admin.users.sync-birthdate-passwords'), [
                'file' => $file,
                'date_format' => 'Y-m-d',
                'only_default_password' => '0',
                'force_change_password' => '0',
                'sync_downstream' => '0',
            ]);

        $this->admin->refresh();
        $this->assertTrue(Hash::check('AdminSecret2026!', $this->admin->password));
    }

    public function test_admin_can_sync_passwords_from_multi_sheet_xlsx_with_excel_serial_dates(): void
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'sipintu_xlsx_').'.xlsx';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);

        // Shared strings: 0=NIS, 1=Nama, 2=Tgl.Lahir, 3=ABDULLOH FADHOL, 4=NAYSILLA ZAHRA MUTIARA, 5=2010-01-29
        $sharedStrings = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="6" uniqueCount="6">
  <si><t>NIS</t></si>
  <si><t>Nama</t></si>
  <si><t>Tgl.Lahir</t></si>
  <si><t>ABDULLOH FADHOL</t></si>
  <si><t>NAYSILLA ZAHRA MUTIARA</t></si>
  <si><t>2010-01-29</t></si>
</sst>
XML;

        // Sheet 1: uses Excel serial date 40129 (= 2009-11-12) for NIS 5085
        $sheet1 = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="5">
      <c r="B5" t="s"><v>0</v></c>
      <c r="D5" t="s"><v>1</v></c>
      <c r="H5" t="s"><v>2</v></c>
    </row>
    <row r="6">
      <c r="B6"><v>5085</v></c>
      <c r="D6" t="s"><v>3</v></c>
      <c r="H6"><v>40129</v></c>
    </row>
  </sheetData>
</worksheet>
XML;

        // Sheet 2: different column positions and string ISO date for NIS 5073
        $sheet2 = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="2">
      <c r="A2" t="s"><v>0</v></c>
      <c r="B2" t="s"><v>1</v></c>
      <c r="C2" t="s"><v>2</v></c>
    </row>
    <row r="3">
      <c r="A3"><v>5073</v></c>
      <c r="B3" t="s"><v>4</v></c>
      <c r="C3" t="s"><v>5</v></c>
    </row>
  </sheetData>
</worksheet>
XML;

        $zip->addFromString('xl/sharedStrings.xml', $sharedStrings);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
        $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2);
        $zip->close();

        $file = new UploadedFile(
            $tmpPath,
            'data_siswa_all.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->actingAs($this->admin)
            ->post(route('admin.users.sync-birthdate-passwords'), [
                'file' => $file,
                'date_format' => 'd/m/Y',
                'only_default_password' => '1',
                'force_change_password' => '1',
                'sync_downstream' => '0',
            ]);

        @unlink($tmpPath);

        $response->assertRedirect();
        $response->assertSessionHas('birthdate_sync_result');

        $result = session('birthdate_sync_result');
        $this->assertTrue($result['success']);
        $this->assertEquals(2, $result['updated']);

        $this->studentDefault->refresh();
        $this->assertTrue(Hash::check('12/11/2009', $this->studentDefault->password));

        $this->studentSecondTable->refresh();
        $this->assertTrue(Hash::check('29/01/2010', $this->studentSecondTable->password));
    }
}
