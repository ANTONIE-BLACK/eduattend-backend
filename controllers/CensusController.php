<?php
// backend/controllers/CensusController.php

require_once __DIR__ . '/../core/Request.php';

class CensusController
{
    /** The census_forms columns that are sent as plain scalars in the request body. */
    private const SCALAR_COLUMNS = [
        'census_year', 'emis_number', 'school_name', 'reg_number', 'reg_status',
        'department_code', 'station_code', 'year_opened', 'zimsec_centre_no',
        'mother_emis', 'mother_reg_no', 'physical_address', 'postal_address',
        'suburb_village', 'cluster_number', 'cluster_name', 'ward_number', 'district',
        'province', 'gps_latitude', 'gps_longitude', 'school_area_code', 'school_phone',
        'school_mobile', 'school_email', 'dist_to_district_office_km',
        'furthest_walk_dist_km', 'furthest_travel_dist_km', 'ra_type', 'ra_name',
        'ra_address', 'ra_area_code', 'ra_phone', 'ra_mobile', 'ra_email',
        'head_surname', 'head_other_names', 'head_cell', 'head_area_code', 'head_phone',
        'head_email', 'school_level', 'num_sessions', 'service_type', 'mode_of_operation',
        'capitation_type', 'classification', 'location_type', 'clinical_remedial',
        'multi_grade', 'has_sdc', 'sdc_community_reps', 'sdc_minutes_kept',
        'sdc_meeting_frequency', 'has_drr_plan', 'has_drr_committee', 'drr_training',
    ];

    /** POST /census — the full 15-section form (principal only) */
    public static function submit(?array $cleanData = null): void
    {
        $me = Auth::requireRole(['principal']);

        // ── 1. Get raw data ──
        $body = $cleanData ?? Request::body();
        if (empty($body)) {
            $body = $_POST;
        }

        // ── 2. Validate Required Core Fields ──
        if (empty($body['school_name']) || empty($body['census_year'])) {
            Response::error('School Name and Census Year are required.', 400);
        }

        // ── 3. Sanitize & Normalize Scalar Fields (XSS & Length Protection) ──
        $sanitizedScalars = [];
        foreach (self::SCALAR_COLUMNS as $col) {
            $val = $body[$col] ?? null;
            
            if ($val !== null) {
                // Strip HTML tags (XSS) and trim whitespace
                $val = trim(strip_tags((string)$val));
                
                // Prevent massive strings from crashing the DB
                if (strlen($val) > 255 && $col !== 'physical_address' && $col !== 'postal_address' && $col !== 'ra_address') {
                    $val = substr($val, 0, 255);
                } else if (strlen($val) > 500) {
                    $val = substr($val, 0, 500);
                }

                // Convert empty strings to NULL for the DB
                if ($val === '') {
                    $val = null;
                }
            }
            $sanitizedScalars[$col] = $val;
        }

        // Specific Email Format Validation
        if (!empty($sanitizedScalars['school_email']) && !filter_var($sanitizedScalars['school_email'], FILTER_VALIDATE_EMAIL)) {
            Response::error('Invalid school email format.', 400);
        }
        if (!empty($sanitizedScalars['head_email']) && !filter_var($sanitizedScalars['head_email'], FILTER_VALIDATE_EMAIL)) {
            Response::error('Invalid head email format.', 400);
        }

        $pdo = getDbConnection();

        // ── 4. Duplicate Check (Prevents submitting twice for the same year) ──
        $checkStmt = $pdo->prepare("SELECT id FROM census_forms WHERE emis_number = :emis AND census_year = :year");
        $checkStmt->execute([
            'emis' => $sanitizedScalars['emis_number'], 
            'year' => $sanitizedScalars['census_year']
        ]);
        if ($checkStmt->fetch()) {
            Response::error("A census form for EMIS {$sanitizedScalars['emis_number']} has already been submitted for {$sanitizedScalars['census_year']}.", 400);
        }

        // ── 5. Begin Transaction ──
        $pdo->beginTransaction();
        try {
            $placeholders = implode(',', array_map(fn($c) => ":$c", self::SCALAR_COLUMNS));
            $colList = implode(',', self::SCALAR_COLUMNS);
            
            $stmt = $pdo->prepare(
                "INSERT INTO census_forms
                    ($colList, multi_grade_grades, hazards_selected, igp_projects_selected,
                     status, submitted_by, submitted_date)
                 VALUES
                    ($placeholders, :mgg, :hz, :igp, 'submitted', :submitted_by, NOW())"
            );

            // Merge sanitized scalars into the params array
            $params = $sanitizedScalars;
            
            // Validate JSON arrays
            $params['mgg'] = isset($body['multi_grade_grades']) && is_array($body['multi_grade_grades']) 
                ? json_encode($body['multi_grade_grades']) : null;
            $params['hz'] = isset($body['hazards_selected']) && is_array($body['hazards_selected']) 
                ? json_encode($body['hazards_selected']) : null;
            $params['igp'] = isset($body['igp_projects_selected']) && is_array($body['igp_projects_selected']) 
                ? json_encode($body['igp_projects_selected']) : null;
                
            $params['submitted_by'] = $me['staff_id'];
            
            $stmt->execute($params);
            $formId = (int)$pdo->lastInsertId();

            // ── 6. Insert Dynamic Rows (Sanitized inside the function) ──
            self::insertRows($pdo, $formId, $body['textbooks'] ?? [], 'census_textbooks',
                ['subject', 'grade', 'tb_count', 'syl_count']);
            self::insertRows($pdo, $formId, $body['staff_entries'] ?? [], 'census_staff_entries',
                ['staff_name', 'ec_number', 'date_joined', 'gender', 'qualification', 'grade_taught']);
            self::insertRows($pdo, $formId, $body['blocks'] ?? [], 'census_blocks',
                ['block_name', 'num_rooms', 'wall_material', 'roof_material', 'floor_material', 'condition']);
            self::insertRows($pdo, $formId, $body['toilets'] ?? [], 'census_toilets',
                ['toilet_type', 'for_whom', 'toilet_count', 'functional']);
            self::insertRows($pdo, $formId, $body['nfe'] ?? [], 'census_nfe',
                ['programme', 'male_learners', 'female_learners', 'age_range']);
            self::insertRows($pdo, $formId, $body['damage'] ?? [], 'census_damage',
                ['facility', 'damage_type', 'cause', 'extent', 'repair_cost']);
            self::insertRows($pdo, $formId, $body['ict'] ?? [], 'census_ict',
                ['category', 'desktops', 'laptops', 'tablets']);
            self::insertRows($pdo, $formId, $body['enrolment'] ?? [], 'census_enrolment',
                ['category', 'grade', 'value']);
            self::insertRows($pdo, $formId, $body['finance'] ?? [], 'census_finance',
                ['entry_type', 'category', 'amount']);

            $pdo->commit();
            Response::success(['form_id' => $formId], 'Census form submitted successfully.');
            
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error('Submission failed: ' . $e->getMessage(), 500);
        }
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function insertRows(PDO $pdo, int $formId, array $rows, string $table, array $fields): void
    {
        if (empty($rows)) {
            return;
        }
        
        $cols = array_merge(['census_form_id'], $fields);
        $placeholders = implode(',', array_map(fn($c) => ":$c", $cols));
        $colList = implode(',', array_map(fn($c) => $c === 'condition' ? '`condition`' : $c, $cols));
        $stmt = $pdo->prepare("INSERT INTO $table ($colList) VALUES ($placeholders)");

        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            
            $params = ['census_form_id' => $formId];
            foreach ($fields as $f) {
                $val = $row[$f] ?? null;
                
                // Sanitize every dynamic string to prevent XSS in tables
                if ($val !== null) {
                    $val = trim(strip_tags((string)$val));
                    if ($val === '') $val = null;
                }
                $params[$f] = $val;
            }
            $stmt->execute($params);
        }
    }

    /** GET /census/show?year=2026 */
    public static function show(): void
    {
        Auth::requireAuth();
        $year = $_GET['year'] ?? '';
        $pdo = getDbConnection();
        $stmt = $pdo->prepare('SELECT * FROM census_forms WHERE census_year = :y');
        $stmt->execute(['y' => $year]);
        $form = $stmt->fetch();
        if (!$form) {
            Response::error('Census form not found for that year.', 404);
        }
        Response::success(['census_form' => $form]);
    }
}