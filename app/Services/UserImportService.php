<?php

namespace App\Services;

use App\Models\Jurusan;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserImportService
{
    /**
     * Download or return CSV Template content for User Import.
     */
    public function getCsvTemplate(): string
    {
        $headers = [
            'name',
            'email',
            'username',
            'external_id',
            'role',
            'jurusan',
            'classroom',
            'phone',
            'password',
            'force_change_password',
        ];

        $sampleRows = [
            [
                'Ahmad Fauzi',
                'ahmad.fauzi@smkn1bangsri.sch.id',
                'ahmadfauzi',
                '2122001',
                'student',
                'PPLG',
                'XII PPLG 1',
                '081234567890',
                'password123',
                'ya',
            ],
            [
                'Siti Rahmawati',
                'siti.rahma@smkn1bangsri.sch.id',
                'sitirahma',
                '2122002',
                'student',
                'AKL',
                'XII AKL 2',
                '081234567891',
                'password123',
                'ya',
            ],
            [
                'Budi Santoso, S.Kom',
                'budi.santoso@smkn1bangsri.sch.id',
                'budisantoso',
                '198501012010011001',
                'teacher',
                'PPLG',
                '',
                '081298765432',
                'GuruBangsri2026!',
                'tidak',
            ],
            [
                'PT Inovasi Digital Mandiri',
                'hrd@inovasidigital.co.id',
                'inovasidigital',
                'DUDI-001',
                'dudi',
                '',
                '',
                '082155566677',
                'MitraDudi2026',
                'ya',
            ],
            [
                'Rian Pratama',
                'rian.alumni@gmail.com',
                'rianpratama',
                '2021055',
                'alumni',
                'TO',
                'Alumni 2024',
                '085678901234',
                'password123',
                'tidak',
            ],
        ];

        $output = fopen('php://temp', 'r+');
        // Add UTF-8 BOM so Excel opens it with proper encoding
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, $headers, ',', '"', '\\');

        foreach ($sampleRows as $row) {
            fputcsv($output, $row, ',', '"', '\\');
        }

        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        return $csvContent;
    }

    /**
     * Process import from an uploaded CSV file.
     */
    public function importFromCsv(UploadedFile $file, bool $updateExisting = true, bool $forcePasswordChangeAll = true): array
    {
        $realPath = $file->getRealPath();
        if (! file_exists($realPath) || ! is_readable($realPath)) {
            return [
                'success' => false,
                'message' => 'File CSV tidak dapat dibaca.',
                'imported' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => ['File tidak dapat dibaca di server.'],
            ];
        }

        $content = file_get_contents($realPath);
        // Strip UTF-8 BOM if present
        $bom = pack('H*', 'EFBBBF');
        $content = preg_replace("/^{$bom}/", '', $content);

        // Detect delimiter (comma vs semicolon vs tab)
        $firstLine = strtok($content, "\r\n");
        $delimiter = ',';
        if ($firstLine !== false) {
            $semicolons = substr_count($firstLine, ';');
            $commas = substr_count($firstLine, ',');
            $tabs = substr_count($firstLine, "\t");

            if ($semicolons > $commas && $semicolons > $tabs) {
                $delimiter = ';';
            } elseif ($tabs > $commas && $tabs > $semicolons) {
                $delimiter = "\t";
            }
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($content));
        if (empty($lines) || count($lines) < 2) {
            return [
                'success' => false,
                'message' => 'File CSV kosong atau tidak memiliki baris data.',
                'imported' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => ['File tidak memiliki baris data minimal 1 baris di bawah header.'],
            ];
        }

        // Parse header
        $rawHeaders = str_getcsv(array_shift($lines), $delimiter);
        $headers = array_map(function ($h) {
            return strtolower(trim(preg_replace('/[^a-zA-Z0-9_]/', '_', $h)));
        }, $rawHeaders);

        // Cache Jurusan lookup table
        $jurusans = Jurusan::all();
        $jurusanMap = [];
        foreach ($jurusans as $j) {
            $jurusanMap[strtoupper(trim($j->kode_jurusan))] = $j->id;
            $jurusanMap[strtolower(trim($j->nama_jurusan))] = $j->id;
        }

        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        DB::beginTransaction();

        try {
            foreach ($lines as $index => $line) {
                $rowNumber = $index + 2; // Line 1 is header, 1-indexed
                if (trim($line) === '') {
                    continue;
                }

                $rowValues = str_getcsv($line, $delimiter);
                if (empty($rowValues) || (count($rowValues) === 1 && trim($rowValues[0]) === '')) {
                    continue;
                }

                // Combine row values with headers
                $row = [];
                foreach ($headers as $colIdx => $colName) {
                    $row[$colName] = isset($rowValues[$colIdx]) ? trim($rowValues[$colIdx]) : null;
                }

                // Name validation
                $name = $row['name'] ?? $row['nama'] ?? null;
                if (! $name) {
                    $errors[] = "Baris {$rowNumber}: Kolom 'name' (nama) wajib diisi.";
                    $skipped++;

                    continue;
                }

                // Email validation
                $email = strtolower($row['email'] ?? '');
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "Baris {$rowNumber}: Format email '{$email}' tidak valid.";
                    $skipped++;

                    continue;
                }

                // Username & External ID
                $username = ! empty($row['username']) ? trim($row['username']) : null;
                $externalId = ! empty($row['external_id']) ? trim($row['external_id']) : (! empty($row['nis']) ? trim($row['nis']) : (! empty($row['nip']) ? trim($row['nip']) : null));

                // Role mapping & normalization
                $rawRole = strtolower($row['role'] ?? 'student');
                $role = match ($rawRole) {
                    'guru', 'teacher', 'pengajar', 'pendidik' => 'teacher',
                    'dudi', 'industri', 'mitra' => 'dudi',
                    'alumni' => 'alumni',
                    'admin', 'administrator' => 'admin',
                    default => 'student',
                };

                // Jurusan mapping
                $jurusanId = null;
                $rawJurusan = strtoupper(trim($row['jurusan'] ?? ''));
                if ($rawJurusan !== '') {
                    $jurusanId = $jurusanMap[$rawJurusan] ?? ($jurusanMap[strtolower($rawJurusan)] ?? null);
                }

                $classroom = ! empty($row['classroom']) ? trim($row['classroom']) : (! empty($row['kelas']) ? trim($row['kelas']) : null);
                $phone = ! empty($row['phone']) ? trim($row['phone']) : (! empty($row['no_telepon']) ? trim($row['no_telepon']) : (! empty($row['no_hp']) ? trim($row['no_hp']) : null));

                // Sanitize phone
                if ($phone) {
                    $phone = preg_replace('/[^0-9]/', '', $phone);
                    if (str_starts_with($phone, '08')) {
                        $phone = '628'.substr($phone, 2);
                    }
                }

                // Password logic
                $rawPassword = $row['password'] ?? null;
                $mustChangePass = $forcePasswordChangeAll;

                if (! empty($row['force_change_password'])) {
                    $val = strtolower(trim($row['force_change_password']));
                    $mustChangePass = in_array($val, ['ya', 'yes', 'true', '1', 'y']);
                }

                if (! $rawPassword) {
                    // Default password fallback: external_id or 'password123'
                    $rawPassword = $externalId ?: 'password123';
                    $mustChangePass = true;
                }

                // Check existing user by email or external_id
                $existingUser = User::where('email', $email)
                    ->orWhere(function ($q) use ($externalId) {
                        if ($externalId) {
                            $q->where('external_id', $externalId);
                        }
                    })
                    ->first();

                if ($existingUser) {
                    if (! $updateExisting) {
                        $skipped++;

                        continue;
                    }

                    // Update existing user
                    $updateData = [
                        'name' => $name,
                        'role' => $role,
                        'status' => 'active',
                    ];

                    if ($username && $existingUser->username !== $username) {
                        // Check if username is already taken by another user
                        $usernameTaken = User::where('username', $username)->where('id', '!=', $existingUser->id)->exists();
                        if (! $usernameTaken) {
                            $updateData['username'] = $username;
                        }
                    }

                    if ($externalId) {
                        $updateData['external_id'] = $externalId;
                    }
                    if ($jurusanId) {
                        $updateData['jurusan_id'] = $jurusanId;
                    }
                    if ($classroom) {
                        $updateData['classroom'] = $classroom;
                    }
                    if ($phone) {
                        $updateData['phone'] = $phone;
                    }

                    // Update password only if explicit non-default password provided in file
                    if (! empty($row['password'])) {
                        $updateData['password'] = Hash::make($rawPassword);
                        $updateData['must_change_password'] = $mustChangePass;
                    }

                    $existingUser->update($updateData);

                    // Sync Spatie role
                    if (class_exists(Role::class)) {
                        $roleObj = Role::where('name', $role)->first();
                        if ($roleObj) {
                            $existingUser->syncRoles([$roleObj]);
                        }
                    }

                    $updated++;
                } else {
                    // Create new user
                    // Check username clash
                    $finalUsername = $username;
                    if (! $finalUsername) {
                        $finalUsername = Str::slug(explode('@', $email)[0], '');
                    }
                    if (User::where('username', $finalUsername)->exists()) {
                        $finalUsername = $finalUsername.'_'.rand(100, 999);
                    }

                    $newUser = User::create([
                        'name' => $name,
                        'email' => $email,
                        'username' => $finalUsername,
                        'external_id' => $externalId,
                        'password' => Hash::make($rawPassword),
                        'role' => $role,
                        'jurusan_id' => $jurusanId,
                        'classroom' => $classroom,
                        'phone' => $phone,
                        'status' => 'active',
                        'wa_notify' => true,
                        'must_change_password' => $mustChangePass,
                        'email_verified_at' => now(),
                    ]);

                    // Assign Spatie role
                    if (class_exists(Role::class)) {
                        $roleObj = Role::where('name', $role)->first();
                        if ($roleObj) {
                            $newUser->assignRole($roleObj);
                        }
                    }

                    $imported++;
                }
            }

            DB::commit();

            AuditLogger::log('users_imported_csv', [
                'imported_count' => $imported,
                'updated_count' => $updated,
                'skipped_count' => $skipped,
                'error_count' => count($errors),
            ], auth()->id());

            return [
                'success' => true,
                'message' => "Import selesai: {$imported} user baru ditambahkan, {$updated} user diperbarui, {$skipped} dilewati.",
                'imported' => $imported,
                'updated' => $updated,
                'skipped' => $skipped,
                'errors' => array_slice($errors, 0, 10), // Return max 10 errors for clean UI
            ];
        } catch (\Throwable $e) {
            DB::rollBack();

            return [
                'success' => false,
                'message' => 'Gagal memproses import data: '.$e->getMessage(),
                'imported' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => [$e->getMessage()],
            ];
        }
    }

    /**
     * Download or return simple CSV template for syncing student passwords from birth dates.
     */
    public function getBirthdatePasswordCsvTemplate(): string
    {
        $headers = ['NIS', 'Nama', 'Tgl.Lahir'];

        $sampleRows = [
            ['5085', 'ABDULLOH FADHOL', '2009-11-12'],
            ['5086', 'AHMAD ROUF', '2009-09-29'],
            ['5049', 'Abelia Ayu Cahyani', '2009-08-12'],
        ];

        $output = fopen('php://temp', 'r+');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, $headers, ',', '"', '\\');

        foreach ($sampleRows as $row) {
            fputcsv($output, $row, ',', '"', '\\');
        }

        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        return $csvContent;
    }

    /**
     * Bulk update existing student passwords based on NIS and Birth Date from CSV file.
     * Supports raw school/PPDB CSV exports with metadata rows, multiple tables, and multi-line cells.
     */
    public function syncPasswordsFromBirthdateCsv(
        UploadedFile $file,
        string $dateFormat = 'd/m/Y',
        bool $onlyDefaultPassword = true,
        bool $forcePasswordChange = true,
        bool $syncDownstream = true,
    ): array {
        $realPath = $file->getRealPath();
        if (! file_exists($realPath) || ! is_readable($realPath)) {
            return [
                'success' => false,
                'message' => 'File CSV tidak dapat dibaca.',
                'updated' => 0,
                'skipped_custom' => 0,
                'already_matched' => 0,
                'not_found' => [],
                'warnings' => ['File tidak dapat dibaca di server.'],
                'total_parsed' => 0,
            ];
        }

        $allowedFormats = [
            'd/m/Y' => ['label' => 'DD/MM/YYYY', 'example' => '12/11/2009'],
            'dmY' => ['label' => 'DDMMYYYY', 'example' => '12112009'],
            'Ymd' => ['label' => 'YYYYMMDD', 'example' => '20091112'],
            'Y-m-d' => ['label' => 'YYYY-MM-DD', 'example' => '2009-11-12'],
            'd-m-Y' => ['label' => 'DD-MM-YYYY', 'example' => '12-11-2009'],
        ];

        if (! isset($allowedFormats[$dateFormat])) {
            $dateFormat = 'd/m/Y';
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        $allRows = [];

        if ($extension === 'xlsx') {
            $xlsxRows = $this->extractRowsFromXlsx($realPath);
            if ($xlsxRows === null) {
                return [
                    'success' => false,
                    'message' => 'File Excel (.xlsx) tidak valid atau tidak dapat dibaca.',
                    'updated' => 0,
                    'skipped_custom' => 0,
                    'already_matched' => 0,
                    'not_found' => [],
                    'warnings' => ['Pastikan file berformat Excel (.xlsx) yang valid dan tidak terproteksi kata sandi.'],
                    'total_parsed' => 0,
                ];
            }
            $allRows = $xlsxRows;
        } else {
            $content = file_get_contents($realPath);
            if ($content === false || trim($content) === '') {
                return [
                    'success' => false,
                    'message' => 'File CSV kosong.',
                    'updated' => 0,
                    'skipped_custom' => 0,
                    'already_matched' => 0,
                    'not_found' => [],
                    'warnings' => ['File CSV tidak memiliki isi.'],
                    'total_parsed' => 0,
                ];
            }

            // Strip UTF-8 BOM if present
            $bom = pack('H*', 'EFBBBF');
            $content = (string) preg_replace("/^{$bom}/", '', $content);

            $delimiter = $this->detectCsvDelimiter($content);

            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $content);
            rewind($stream);

            while (($rowValues = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
                $allRows[] = $rowValues;
            }

            fclose($stream);
        }

        if (empty($allRows)) {
            return [
                'success' => false,
                'message' => 'File tidak memiliki baris data.',
                'updated' => 0,
                'skipped_custom' => 0,
                'already_matched' => 0,
                'not_found' => [],
                'warnings' => ['File kosong atau tidak berisi tabel data siswa.'],
                'total_parsed' => 0,
            ];
        }

        $nisHeaders = ['nis', 'external_id', 'no_induk', 'nomor_induk'];
        $dobHeaders = ['tgl_lahir', 'tanggal_lahir', 'tgllahir', 'dob', 'birth_date', 'birthdate', 'tgl_lhr'];
        $nameHeaders = ['nama', 'name', 'nama_siswa', 'nama_lengkap'];

        $nisCol = null;
        $dobCol = null;
        $nameCol = null;
        $headerFoundCount = 0;

        $parsedRows = [];
        $warnings = [];
        $lineIndex = 0;

        foreach ($allRows as $rowValues) {
            $lineIndex++;

            // Sheet boundary marker resets active column mapping for next worksheet
            if ($rowValues === ['__SHEET_BREAK__']) {
                $nisCol = null;
                $dobCol = null;
                $nameCol = null;

                continue;
            }

            // Skip completely empty rows
            $nonEmpty = array_filter($rowValues, fn ($v) => trim((string) $v) !== '');
            if (empty($nonEmpty)) {
                continue;
            }

            // Detect if this row is a header row (supports multiple tables/sheets in one file)
            $normalizedCells = array_map(fn ($v) => $this->normalizeCsvHeader((string) $v), $rowValues);
            $detectedNisCol = null;
            $detectedDobCol = null;
            $detectedNameCol = null;

            foreach ($normalizedCells as $idx => $cell) {
                if ($detectedNisCol === null && in_array($cell, $nisHeaders, true)) {
                    $detectedNisCol = $idx;
                }
                if ($detectedDobCol === null && in_array($cell, $dobHeaders, true)) {
                    $detectedDobCol = $idx;
                }
                if ($detectedNameCol === null && in_array($cell, $nameHeaders, true)) {
                    $detectedNameCol = $idx;
                }
            }

            if ($detectedNisCol !== null && $detectedDobCol !== null) {
                $nisCol = $detectedNisCol;
                $dobCol = $detectedDobCol;
                $nameCol = $detectedNameCol;
                $headerFoundCount++;

                continue;
            }

            // Skip metadata rows before any valid header is discovered
            if ($nisCol === null || $dobCol === null) {
                continue;
            }

            $rawNis = isset($rowValues[$nisCol]) ? trim((string) $rowValues[$nisCol]) : '';
            $rawDob = isset($rowValues[$dobCol]) ? trim((string) $rowValues[$dobCol]) : '';
            $rawName = ($nameCol !== null && isset($rowValues[$nameCol])) ? trim((string) $rowValues[$nameCol]) : '';

            // Normalize Excel numeric NIS like "5085.0" -> "5085"
            if (preg_match('/^\d+\.0+$/', $rawNis)) {
                $rawNis = explode('.', $rawNis)[0];
            }

            // Skip summary/footer rows or rows without NIS
            if ($rawNis === '' || in_array(strtolower($rawNis), ['nis', 'jumlah', 'total', 'laki-laki', 'perempuan', '0'], true)) {
                continue;
            }

            if ($rawDob === '') {
                $warnings[] = "Baris {$lineIndex} (NIS {$rawNis}): Tanggal lahir kosong, dilewati.";

                continue;
            }

            $parsedDate = $this->parseBirthDate($rawDob);
            if (! $parsedDate) {
                $warnings[] = "Baris {$lineIndex} (NIS {$rawNis}): Format tanggal lahir '{$rawDob}' tidak dikenali.";

                continue;
            }

            $parsedRows[$rawNis] = [
                'nis' => $rawNis,
                'name' => $rawName,
                'raw_dob' => $rawDob,
                'password' => $parsedDate->format($dateFormat),
                'line' => $lineIndex,
            ];
        }

        if ($headerFoundCount === 0) {
            return [
                'success' => false,
                'message' => "Kolom 'NIS' dan 'Tgl.Lahir' tidak ditemukan dalam file.",
                'updated' => 0,
                'skipped_custom' => 0,
                'already_matched' => 0,
                'not_found' => [],
                'warnings' => ["Pastikan file Excel/CSV memiliki header kolom 'NIS' dan 'Tgl.Lahir' (atau 'tanggal_lahir')."],
                'total_parsed' => 0,
            ];
        }

        if (empty($parsedRows)) {
            return [
                'success' => false,
                'message' => 'Tidak ada baris data NIS & tanggal lahir yang valid untuk diproses.',
                'updated' => 0,
                'skipped_custom' => 0,
                'already_matched' => 0,
                'not_found' => [],
                'warnings' => array_slice($warnings, 0, 20),
                'total_parsed' => 0,
            ];
        }

        $nisKeys = array_keys($parsedRows);
        $matchedUsers = User::whereIn('external_id', $nisKeys)
            ->orWhereIn('username', $nisKeys)
            ->get();

        $userMap = [];
        foreach ($matchedUsers as $u) {
            if (! empty($u->external_id)) {
                $userMap[(string) $u->external_id] = $u;
            }
            if (! empty($u->username) && ! isset($userMap[(string) $u->username])) {
                $userMap[(string) $u->username] = $u;
            }
        }

        $updated = 0;
        $skippedCustom = 0;
        $alreadyMatched = 0;
        $notFound = [];
        $updatedUsers = [];

        DB::beginTransaction();

        try {
            foreach ($parsedRows as $nis => $item) {
                $user = $userMap[(string) $nis] ?? null;

                if (! $user) {
                    $notFound[] = [
                        'nis' => $nis,
                        'name' => $item['name'] ?: '-',
                    ];

                    continue;
                }

                // Never overwrite administrator accounts via bulk student birthdate sync
                if ($user->isAdmin()) {
                    $warnings[] = "NIS {$nis}: Dilewati karena akun berstatus Administrator.";

                    continue;
                }

                $targetPassword = $item['password'];

                if (Hash::check($targetPassword, $user->password) && (bool) $user->must_change_password === $forcePasswordChange) {
                    $alreadyMatched++;

                    continue;
                }

                if ($onlyDefaultPassword && ! $user->isUsingDefaultPassword()) {
                    $skippedCustom++;

                    continue;
                }

                $user->update([
                    'password' => Hash::make($targetPassword),
                    'must_change_password' => $forcePasswordChange,
                ]);

                $updatedUsers[] = $user;
                $updated++;
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return [
                'success' => false,
                'message' => 'Gagal memperbarui password massal: '.$e->getMessage(),
                'updated' => 0,
                'skipped_custom' => 0,
                'already_matched' => 0,
                'not_found' => [],
                'warnings' => [$e->getMessage()],
                'total_parsed' => count($parsedRows),
            ];
        }

        // Broadcast downstream password changes after commit
        if ($syncDownstream && ! empty($updatedUsers)) {
            $passwordSyncService = app(PasswordSyncService::class);
            foreach ($updatedUsers as $updatedUser) {
                $passwordSyncService->broadcastPasswordChange($updatedUser);
            }
        }

        AuditLogger::log('users_password_synced_from_birthdate_csv', [
            'total_parsed' => count($parsedRows),
            'updated_count' => $updated,
            'skipped_custom_password_count' => $skippedCustom,
            'already_matched_count' => $alreadyMatched,
            'not_found_count' => count($notFound),
            'warning_count' => count($warnings),
            'date_format' => $dateFormat,
            'only_default_password' => $onlyDefaultPassword,
            'force_change_password' => $forcePasswordChange,
            'sync_downstream' => $syncDownstream,
        ], auth()->id());

        $formatInfo = $allowedFormats[$dateFormat];

        return [
            'success' => true,
            'message' => "Sinkronisasi password selesai: {$updated} akun diperbarui (format {$formatInfo['label']}), {$skippedCustom} dilewati (sudah ganti sandi), ".count($notFound).' NIS tidak ditemukan.',
            'updated' => $updated,
            'skipped_custom' => $skippedCustom,
            'already_matched' => $alreadyMatched,
            'not_found' => array_slice($notFound, 0, 50),
            'not_found_total' => count($notFound),
            'warnings' => array_slice($warnings, 0, 20),
            'total_parsed' => count($parsedRows),
            'date_format_label' => $formatInfo['label'],
            'date_format_example' => $formatInfo['example'],
            'must_change' => $forcePasswordChange,
            'sync_downstream' => $syncDownstream,
        ];
    }

    /**
     * Normalize CSV header text into snake_case identifier.
     */
    protected function normalizeCsvHeader(string $header): string
    {
        $normalized = strtolower(trim($header));
        $normalized = (string) preg_replace('/[^a-z0-9]+/', '_', $normalized);

        return trim($normalized, '_');
    }

    /**
     * Detect CSV delimiter from content by scanning lines with column separators.
     */
    protected function detectCsvDelimiter(string $content): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $content, 25);
        $sampleLine = '';

        foreach ($lines as $line) {
            if (stripos($line, 'nis') !== false && (stripos($line, 'lahir') !== false || stripos($line, 'dob') !== false)) {
                $sampleLine = $line;
                break;
            }
            if ($sampleLine === '' && trim($line) !== '') {
                $sampleLine = $line;
            }
        }

        $semicolons = substr_count($sampleLine, ';');
        $commas = substr_count($sampleLine, ',');
        $tabs = substr_count($sampleLine, "\t");

        if ($semicolons > $commas && $semicolons > $tabs) {
            return ';';
        }
        if ($tabs > $commas && $tabs > $semicolons) {
            return "\t";
        }

        return ',';
    }

    /**
     * Parse various Indonesian, ISO, and Excel serial birth date formats into a Carbon instance.
     */
    protected function parseBirthDate(string $rawDate): ?Carbon
    {
        $clean = trim($rawDate);
        if ($clean === '') {
            return null;
        }

        // Handle Excel numeric serial dates (e.g. 40129 -> 2009-11-12)
        if (is_numeric($clean)) {
            $serial = (float) $clean;
            // Excel serial range roughly 1950 (18264) to 2030 (47848)
            if ($serial >= 18000 && $serial <= 48000) {
                $days = (int) floor($serial);

                return Carbon::create(1899, 12, 30, 0, 0, 0)->addDays($days);
            }
        }

        // Translate Indonesian month names to English for Carbon parsing
        $indoMonths = [
            'januari' => 'January', 'februari' => 'February', 'pebruari' => 'February',
            'maret' => 'March', 'april' => 'April', 'mei' => 'May',
            'juni' => 'June', 'juli' => 'July', 'agustus' => 'August',
            'september' => 'September', 'oktober' => 'October',
            'november' => 'November', 'nopember' => 'November', 'desember' => 'December',
        ];
        $normalizedMonth = str_ireplace(array_keys($indoMonths), array_values($indoMonths), $clean);

        $formats = [
            'Y-m-d',
            'Y/m/d',
            'd-m-Y',
            'd/m/Y',
            'd.m.Y',
            'j-n-Y',
            'j/n/Y',
            'd F Y',
            'j F Y',
            'd M Y',
            'j M Y',
        ];

        foreach ($formats as $fmt) {
            try {
                $dt = Carbon::createFromFormat('!'.$fmt, $normalizedMonth);
                if ($dt !== false && $dt->year >= 1950 && $dt->year <= 2030) {
                    return $dt;
                }
            } catch (\Throwable) {
                // Try next format
            }
        }

        try {
            $dt = Carbon::parse($normalizedMonth);
            if ($dt->year >= 1950 && $dt->year <= 2030) {
                return $dt;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Extract all rows from all worksheets inside an .xlsx file using native ZipArchive + SimpleXML.
     *
     * @return array<int, array<int, string>>|null
     */
    protected function extractRowsFromXlsx(string $filePath): ?array
    {
        if (! class_exists(\ZipArchive::class)) {
            return null;
        }

        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            return null;
        }

        try {
            // 1. Read shared strings table if present
            $sharedStrings = [];
            $sharedStringsXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedStringsXml !== false) {
                $sst = @simplexml_load_string($sharedStringsXml);
                if ($sst !== false) {
                    foreach ($sst->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string) $si->t;
                        } elseif (isset($si->r)) {
                            $text = '';
                            foreach ($si->r as $run) {
                                $text .= (string) $run->t;
                            }
                            $sharedStrings[] = $text;
                        } else {
                            $sharedStrings[] = '';
                        }
                    }
                }
            }

            // 2. Discover all worksheet XML files in natural order (sheet1.xml, sheet2.xml, ...)
            $sheetEntries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if ($entryName !== false && preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $entryName)) {
                    $sheetEntries[] = $entryName;
                }
            }

            if (empty($sheetEntries)) {
                $zip->close();

                return null;
            }

            natsort($sheetEntries);

            $allRows = [];
            foreach ($sheetEntries as $sheetIdx => $sheetPath) {
                if ($sheetIdx > 0) {
                    $allRows[] = ['__SHEET_BREAK__'];
                }

                $sheetXmlContent = $zip->getFromName($sheetPath);
                if ($sheetXmlContent === false) {
                    continue;
                }

                $sheetXml = @simplexml_load_string($sheetXmlContent);
                if ($sheetXml === false || ! isset($sheetXml->sheetData)) {
                    continue;
                }

                foreach ($sheetXml->sheetData->row as $rowNode) {
                    $rowArray = [];
                    $fallbackCol = 0;

                    foreach ($rowNode->c as $cell) {
                        $ref = (string) ($cell['r'] ?? '');
                        if (preg_match('/^([A-Z]+)\d+$/i', $ref, $m)) {
                            $colIdx = $this->excelColumnToIndex($m[1]);
                        } else {
                            $colIdx = $fallbackCol;
                        }
                        $fallbackCol = $colIdx + 1;

                        $type = (string) ($cell['t'] ?? '');
                        $value = '';

                        if ($type === 's') {
                            $idx = (int) ($cell->v ?? -1);
                            $value = $sharedStrings[$idx] ?? '';
                        } elseif ($type === 'inlineStr') {
                            if (isset($cell->is->t)) {
                                $value = (string) $cell->is->t;
                            } elseif (isset($cell->is->r)) {
                                foreach ($cell->is->r as $run) {
                                    $value .= (string) $run->t;
                                }
                            }
                        } else {
                            $value = isset($cell->v) ? (string) $cell->v : '';
                        }

                        $rowArray[$colIdx] = $value;
                    }

                    if (! empty($rowArray)) {
                        $maxCol = max(array_keys($rowArray));
                        $denseRow = [];
                        for ($c = 0; $c <= $maxCol; $c++) {
                            $denseRow[$c] = $rowArray[$c] ?? '';
                        }
                        $allRows[] = $denseRow;
                    }
                }
            }

            $zip->close();

            return $allRows;
        } catch (\Throwable) {
            $zip->close();

            return null;
        }
    }

    /**
     * Convert Excel column letters (A, B, ..., Z, AA, AB) into 0-based index.
     */
    protected function excelColumnToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        $length = strlen($letters);
        for ($i = 0; $i < $length; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }
}
