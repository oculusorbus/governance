<?php
session_start();
require_once 'config.php';
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json');

try {
    $pdo = new PDO(
        'sqlsrv:Server=' . DB_HOST . ';Database=' . DB_NAME,
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    echo json_encode(['error' => 'DB connection failed']);
    exit;
}

/**
 * Append an accessibility-score observation to dubbot_score_history.
 *
 * Run-length encoded: if the site's most recent row already carries this
 * accessibility value, extend that row's last_seen_at instead of inserting a
 * duplicate. Comparison is null-safe — SQL Server has no IS NOT DISTINCT
 * FROM, so the EXISTS/INTERSECT idiom stands in for it, and a site whose
 * score is NULL both before and after counts as unchanged rather than
 * inserting a new row on every refresh.
 */
function dubbot_history_record(PDO $pdo, int $siteId, $accessibility, $score, $pagesCount): void {
    $extend = $pdo->prepare("
        UPDATE h
           SET last_seen_at = SYSUTCDATETIME()
          FROM dubbot_score_history h
         WHERE h.id = (SELECT TOP 1 id FROM dubbot_score_history
                        WHERE site_id = ? ORDER BY first_seen_at DESC, id DESC)
           AND EXISTS (SELECT h.accessibility
                       INTERSECT
                       SELECT CAST(? AS DECIMAL(6,2)))
    ");
    $extend->execute([$siteId, $accessibility]);
    if ($extend->rowCount() > 0) {
        return;
    }

    $pdo->prepare("
        INSERT INTO dubbot_score_history
            (site_id, accessibility, score, pages_count, source)
        VALUES (?, ?, ?, ?, 'refresh')
    ")->execute([$siteId, $accessibility, $score, $pagesCount]);
}

/**
 * Mark the latest history row for each of these sites as still observed.
 * One set-based statement rather than a query per site — this runs for every
 * matched site on every refresh, not just the changed ones.
 */
function dubbot_history_touch(PDO $pdo, array $siteIds): int {
    if (!$siteIds) return 0;
    $in = implode(',', array_fill(0, count($siteIds), '?'));
    // Seed a baseline row for any observed site that has no history at all.
    // Without this, a site whose score never moves would never be written:
    // the per-site append above only fires on a change, so stable sites would
    // hold an empty history indefinitely. This also means history bootstraps
    // itself from the current snapshot on the first refresh after deployment,
    // with no separate migration step.
    $seed = $pdo->prepare("
        INSERT INTO dubbot_score_history
            (site_id, accessibility, score, pages_count, source)
        SELECT d.site_id, d.accessibility, d.score, d.pages_count, 'refresh'
          FROM dubbot_stats d
         WHERE d.site_id IN ($in)
           AND NOT EXISTS (SELECT 1 FROM dubbot_score_history h
                            WHERE h.site_id = d.site_id)
    ");
    $seed->execute($siteIds);

    $stmt = $pdo->prepare("
        UPDATE h
           SET last_seen_at = SYSUTCDATETIME()
          FROM dubbot_score_history h
          JOIN (SELECT site_id, MAX(id) AS id
                  FROM dubbot_score_history
                 WHERE site_id IN ($in)
                 GROUP BY site_id) latest
            ON h.id = latest.id
    ");
    $stmt->execute($siteIds);
    return $stmt->rowCount() + $seed->rowCount();
}

$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? ($_GET['action'] ?? '');

// ── Authorisation ────────────────────────────────────────────────────────
// This is the real security boundary. UTS restricts the Entra app to
// employees, so any employee can authenticate — authentication proves
// employment, not trust. Hiding buttons in app.php is UX; these checks are
// what actually stops a viewer editing the directory.
//
// Default-deny by omission: an action not named below requires 'editor', so
// a new action added later is gated until someone decides otherwise.
const API_READ_ACTIONS  = ['get_roles', 'search_employees', 'get_vp_leads',
                           'get_score_history'];
const API_ADMIN_ACTIONS = ['delete_site', 'import_dubbot_history'];

if (in_array($action, API_ADMIN_ACTIONS, true)) {
    api_require_role('admin');
} elseif (in_array($action, API_READ_ACTIONS, true)) {
    api_require_role('viewer');
} else {
    api_require_role('editor');
}

// Whitelisted direct text columns on sites
const TEXT_FIELDS = ['url', 'site_name', 'description'];

// Whitelisted FK columns on sites -> which lookup table they reference
const FK_FIELDS = [
    'vp_area_id'            => 'vp_areas',
    'college_dept_id'       => 'colleges_depts',
    'support_platform_id'   => 'support_platforms',
    'server_id'             => 'servers',
    'platform_id'           => 'platforms',
    'audience_id'           => 'audiences',
    'category_id'           => 'categories',
    'second_category_id'    => 'categories',
];

try { switch ($action) {

    // ── Update a plain text or FK field on a site ─────────────────────────
    case 'update_site':
        $siteId = (int)($input['site_id'] ?? 0);
        $field  = $input['field'] ?? '';
        $value  = $input['value'] ?? null;

        if (in_array($field, TEXT_FIELDS, true)) {
            $pdo->prepare("UPDATE sites SET [$field] = ? WHERE id = ?")
                ->execute([$value ?: null, $siteId]);
            echo json_encode(['success' => true]);

        } elseif (array_key_exists($field, FK_FIELDS)) {
            $val = ($value !== '' && $value !== null) ? (int)$value : null;
            $pdo->prepare("UPDATE sites SET [$field] = ? WHERE id = ?")
                ->execute([$val, $siteId]);
            echo json_encode(['success' => true]);

        } else {
            echo json_encode(['error' => 'Invalid field']);
        }
        break;

    // ── Update a URL-type field (support_intake_url or datastudio) ────────
    // These live in their own lookup tables; find-or-create the record.
    case 'update_link':
        $siteId   = (int)($input['site_id'] ?? 0);
        $linkType = $input['link_type'] ?? '';
        $url      = trim($input['url'] ?? '');

        $map = [
            'intake'    => ['support_intake_urls', 'support_intake_url_id'],
            'datastudio'=> ['datastudios',          'datastudio_id'],
        ];

        if (!isset($map[$linkType])) { echo json_encode(['error' => 'Invalid link type']); break; }
        [$table, $fkCol] = $map[$linkType];

        if ($url === '') {
            $pdo->prepare("UPDATE sites SET [$fkCol] = NULL WHERE id = ?")->execute([$siteId]);
            echo json_encode(['success' => true, 'id' => null, 'url' => '']);
            break;
        }

        $stmt = $pdo->prepare("SELECT id FROM [$table] WHERE url = ?");
        $stmt->execute([$url]);
        $row = $stmt->fetch();
        if ($row) {
            $linkId = $row['id'];
        } else {
            $pdo->prepare("INSERT INTO [$table] (url) VALUES (?)")->execute([$url]);
            $linkId = (int)$pdo->lastInsertId();
        }
        $pdo->prepare("UPDATE sites SET [$fkCol] = ? WHERE id = ?")->execute([$linkId, $siteId]);
        echo json_encode(['success' => true, 'id' => $linkId, 'url' => $url]);
        break;

    // ── Get all roles for a site ──────────────────────────────────────────
    case 'get_roles':
        $siteId = (int)($input['site_id'] ?? 0);
        $stmt = $pdo->prepare("
            SELECT sr.id AS role_id, sr.role,
                   e.id  AS employee_id, e.first_name, e.last_name, e.email
            FROM site_roles sr
            JOIN employees e ON sr.employee_id = e.id
            WHERE sr.site_id = ?
            ORDER BY sr.role, e.last_name, e.first_name
        ");
        $stmt->execute([$siteId]);
        echo json_encode(['success' => true, 'roles' => $stmt->fetchAll()]);
        break;

    // ── Add an employee to a site role ────────────────────────────────────
    case 'add_role':
        $siteId     = (int)($input['site_id']     ?? 0);
        $employeeId = (int)($input['employee_id'] ?? 0);
        $role       = $input['role'] ?? '';
        $validRoles = ['college_communicator','site_owner','content_lead','tech_lead','admin_contact'];

        if (!in_array($role, $validRoles, true)) { echo json_encode(['error' => 'Invalid role']); break; }

        // Prevent duplicate assignment
        $check = $pdo->prepare("SELECT id FROM site_roles WHERE site_id=? AND employee_id=? AND role=?");
        $check->execute([$siteId, $employeeId, $role]);
        if ($check->fetch()) { echo json_encode(['success' => true, 'duplicate' => true]); break; }

        $pdo->prepare("INSERT INTO site_roles (site_id, employee_id, role) VALUES (?,?,?)")
            ->execute([$siteId, $employeeId, $role]);
        echo json_encode(['success' => true, 'role_id' => (int)$pdo->lastInsertId()]);
        break;

    // ── Remove an employee from a site role ───────────────────────────────
    case 'remove_role':
        $roleId = (int)($input['role_id'] ?? 0);
        $pdo->prepare("DELETE FROM site_roles WHERE id = ?")->execute([$roleId]);
        echo json_encode(['success' => true]);
        break;

    // ── Employee search (for people modal autocomplete) ───────────────────
    case 'search_employees':
        $q = '%' . ($input['q'] ?? '') . '%';
        $stmt = $pdo->prepare("
            SELECT TOP (25) id, first_name, last_name, email
            FROM employees
            WHERE last_name LIKE ? OR first_name LIKE ? OR email LIKE ?
            ORDER BY last_name, first_name
        ");
        $stmt->execute([$q, $q, $q]);
        echo json_encode($stmt->fetchAll());
        break;

    // ── Get VP leads for a VP area ────────────────────────────────────────
    // vp_area_leads has no surrogate id; use employee_id as the identifier.
    case 'get_vp_leads':
        $vpAreaId = (int)($input['vp_area_id'] ?? 0);
        $stmt = $pdo->prepare("
            SELECT e.id AS lead_id, e.first_name, e.last_name, e.email
            FROM vp_area_leads val
            JOIN employees e ON val.employee_id = e.id
            WHERE val.vp_area_id = ?
            ORDER BY e.last_name, e.first_name
        ");
        $stmt->execute([$vpAreaId]);
        echo json_encode(['success' => true, 'leads' => $stmt->fetchAll()]);
        break;

    // ── Add a VP lead ─────────────────────────────────────────────────────
    case 'add_vp_lead':
        $vpAreaId   = (int)($input['vp_area_id']   ?? 0);
        $employeeId = (int)($input['employee_id'] ?? 0);
        $check = $pdo->prepare("SELECT 1 FROM vp_area_leads WHERE vp_area_id=? AND employee_id=?");
        $check->execute([$vpAreaId, $employeeId]);
        if ($check->fetch()) { echo json_encode(['success' => true, 'duplicate' => true]); break; }
        $pdo->prepare("INSERT INTO vp_area_leads (vp_area_id, employee_id) VALUES (?,?)")
            ->execute([$vpAreaId, $employeeId]);
        // Return employee_id as lead_id (used as remove key since table has no surrogate id)
        echo json_encode(['success' => true, 'lead_id' => $employeeId]);
        break;

    // ── Remove a VP lead ──────────────────────────────────────────────────
    case 'remove_vp_lead':
        $employeeId = (int)($input['lead_id']     ?? 0);  // lead_id IS employee_id
        $vpAreaId   = (int)($input['vp_area_id']  ?? 0);
        $pdo->prepare("DELETE FROM vp_area_leads WHERE vp_area_id = ? AND employee_id = ?")
            ->execute([$vpAreaId, $employeeId]);
        echo json_encode(['success' => true]);
        break;

    // ── Add a new row to a lookup table ──────────────────────────────────
    case 'add_lookup':
        $key   = $input['key']   ?? '';
        $value = trim($input['value'] ?? '');
        $map   = [
            'vp_areas'          => ['vp_areas',         'code'],
            'colleges_depts'    => ['colleges_depts',    'name'],
            'support_platforms' => ['support_platforms', 'name'],
            'servers'           => ['servers',           'name'],
            'platforms'         => ['platforms',         'name'],
            'audiences'         => ['audiences',         'name'],
            'categories'        => ['categories',        'name'],
        ];
        if (!isset($map[$key]) || $value === '') {
            echo json_encode(['error' => 'Invalid lookup or empty value']); break;
        }
        [$table, $field] = $map[$key];
        $stmt = $pdo->prepare("SELECT id FROM [$table] WHERE [$field] = ?");
        $stmt->execute([$value]);
        $existing = $stmt->fetch();
        if ($existing) {
            echo json_encode(['success' => true, 'id' => (int)$existing['id'], 'existing' => true]);
            break;
        }
        $pdo->prepare("INSERT INTO [$table] ([$field]) VALUES (?)")->execute([$value]);
        echo json_encode(['success' => true, 'id' => (int)$pdo->lastInsertId()]);
        break;

    // ── Update an employee's name or email ───────────────────────────────
    case 'update_employee':
        $empId = (int)($input['employee_id'] ?? 0);
        $field = $input['field'] ?? '';
        $value = trim($input['value'] ?? '');
        $allowed = ['first_name', 'last_name', 'email'];
        if (!in_array($field, $allowed, true) || !$empId) {
            echo json_encode(['error' => 'Invalid field or ID']); break;
        }
        if ($field === 'email') $value = strtolower($value);
        $pdo->prepare("UPDATE employees SET [$field] = ? WHERE id = ?")
            ->execute([$value ?: null, $empId]);
        echo json_encode(['success' => true]);
        break;

    // ── Add a new employee ────────────────────────────────────────────────
    case 'add_employee':
        $first = trim($input['first_name'] ?? '');
        $last  = trim($input['last_name']  ?? '');
        $email = strtolower(trim($input['email'] ?? ''));
        if (!$first || !$last || !$email) {
            echo json_encode(['error' => 'First name, last name, and email are required']); break;
        }
        // Return existing record if email already in use
        $stmt = $pdo->prepare("SELECT id, first_name, last_name, email FROM employees WHERE email = ?");
        $stmt->execute([$email]);
        $existing = $stmt->fetch();
        if ($existing) {
            echo json_encode(['success' => true, 'id' => (int)$existing['id'],
                'existing' => true, 'match' => 'email',
                'first_name' => $existing['first_name'], 'last_name' => $existing['last_name'],
                'email' => $existing['email']]);
            break;
        }
        // Return existing record if exact name already in use
        $stmt = $pdo->prepare("SELECT id, first_name, last_name, email FROM employees WHERE first_name = ? AND last_name = ?");
        $stmt->execute([$first, $last]);
        $existing = $stmt->fetch();
        if ($existing) {
            echo json_encode(['success' => true, 'id' => (int)$existing['id'],
                'existing' => true, 'match' => 'name',
                'first_name' => $existing['first_name'], 'last_name' => $existing['last_name'],
                'email' => $existing['email']]);
            break;
        }
        $pdo->prepare("INSERT INTO employees (first_name, last_name, email) VALUES (?,?,?)")
            ->execute([$first, $last, $email]);
        echo json_encode(['success' => true, 'id' => (int)$pdo->lastInsertId()]);
        break;

    // ── Save DubBot stats (upsert, only changed rows sent from JS) ───────
    case 'save_dubbot_stats':
        $rows = $input['stats'] ?? [];
        // No early return on an empty $rows: the steady-state refresh changes
        // nothing, and that is precisely the case where the observation bump
        // below is the only evidence the scan happened.
        $stmt = $pdo->prepare("
            MERGE dubbot_stats AS target
            USING (SELECT ? AS site_id) AS src
                ON target.site_id = src.site_id
            WHEN MATCHED THEN
                UPDATE SET
                    score          = ?,
                    accessibility  = ?,
                    best_practices = ?,
                    web_governance = ?,
                    seo            = ?,
                    bad_links      = ?,
                    spelling       = ?,
                    pages_count    = ?,
                    updated_at     = SYSUTCDATETIME()
            WHEN NOT MATCHED THEN
                INSERT (site_id, score, accessibility, best_practices, web_governance,
                        seo, bad_links, spelling, pages_count)
                VALUES (src.site_id, ?, ?, ?, ?, ?, ?, ?, ?);
        ");
        $saved = 0;
        foreach ($rows as $r) {
            $siteId = (int)($r['site_id'] ?? 0);
            if (!$siteId) continue;
            // Named before being flattened — the history call below needs
            // three of these by meaning, and positional indices into $vals
            // would silently log the wrong metric if the MERGE's column order
            // ever changed.
            $score         = isset($r['score'])          ? (float)$r['score']          : null;
            $accessibility = isset($r['accessibility'])  ? (float)$r['accessibility']  : null;
            $pagesCount    = isset($r['pages_count'])    ? (int)$r['pages_count']      : null;
            $vals = [
                $score,
                $accessibility,
                isset($r['best_practices']) ? (float)$r['best_practices'] : null,
                isset($r['web_governance']) ? (float)$r['web_governance'] : null,
                isset($r['seo'])            ? (float)$r['seo']            : null,
                isset($r['bad_links'])      ? (float)$r['bad_links']      : null,
                isset($r['spelling'])       ? (float)$r['spelling']       : null,
                $pagesCount,
            ];
            // $vals appears twice: once for the MERGE's UPDATE branch, once for its INSERT branch
            $stmt->execute([$siteId, ...$vals, ...$vals]);
            dubbot_history_record($pdo, $siteId, $accessibility, $score, $pagesCount);
            $saved++;
        }

        // Sites whose scores did not change still need their observation
        // recorded, otherwise the history cannot distinguish "score held
        // steady" from "we stopped looking". The client sends every matched
        // site here, not just the changed ones.
        $observed = array_values(array_unique(array_filter(
            array_map('intval', (array)($input['observed'] ?? []))
        )));
        $touched = $observed ? dubbot_history_touch($pdo, $observed) : 0;

        echo json_encode(['success' => true, 'saved' => $saved, 'observed' => $touched]);
        break;

    // ── Read retained accessibility-score history for one site ───────────
    // The evidence-retention read for finding #2. Returns oldest-first so the
    // series can be charted or tabulated directly.
    case 'get_score_history':
        $siteId = (int)($input['site_id'] ?? $_GET['site_id'] ?? 0);
        if (!$siteId) { echo json_encode(['error' => 'site_id required']); break; }
        $stmt = $pdo->prepare("
            SELECT accessibility, score, pages_count, source,
                   CONVERT(VARCHAR(19), first_seen_at, 126) AS first_seen_at,
                   CONVERT(VARCHAR(19), last_seen_at,  126) AS last_seen_at
              FROM dubbot_score_history
             WHERE site_id = ?
             ORDER BY first_seen_at, id
        ");
        $stmt->execute([$siteId]);
        echo json_encode(['success' => true, 'site_id' => $siteId,
                          'history' => $stmt->fetchAll()]);
        break;

    // ── One-time historical backfill from DubBot trend data ──────────────
    // The action plan commits to seeding history from DubBot's own trend
    // history so cycle-over-cycle comparisons are usable before the app has
    // accumulated its own. Rows are inserted with explicit timestamps and
    // marked source='backfill' so imported values are never mistaken for
    // observations this app actually made. Idempotent per (site, timestamp).
    case 'import_dubbot_history':
        $rows = $input['rows'] ?? [];
        if (empty($rows)) { echo json_encode(['success' => true, 'imported' => 0]); break; }
        $stmt = $pdo->prepare("
            INSERT INTO dubbot_score_history
                (site_id, accessibility, score, pages_count,
                 first_seen_at, last_seen_at, source)
            SELECT ?, ?, ?, ?, ?, ?, 'backfill'
             WHERE NOT EXISTS (
                SELECT 1 FROM dubbot_score_history
                 WHERE site_id = ? AND first_seen_at = ? AND source = 'backfill')
        ");
        $imported = 0;
        $skipped  = 0;
        foreach ($rows as $r) {
            $siteId = (int)($r['site_id'] ?? 0);
            $at     = (string)($r['observed_at'] ?? '');
            // Expect ISO-8601 'YYYY-MM-DD' or 'YYYY-MM-DDTHH:MM:SS'.
            if (!$siteId || !preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?)?$/', $at)) {
                $skipped++;
                continue;
            }
            $stmt->execute([
                $siteId,
                isset($r['accessibility']) ? (float)$r['accessibility'] : null,
                isset($r['score'])         ? (float)$r['score']         : null,
                isset($r['pages_count'])   ? (int)$r['pages_count']     : null,
                $at, $at,
                $siteId, $at,
            ]);
            $imported += $stmt->rowCount();
        }
        echo json_encode(['success' => true, 'imported' => $imported, 'skipped' => $skipped]);
        break;

    // ── Save DubBot enrollment status for Content/Tech Lead employees ─────
    case 'save_dubbot_enrollment':
        $rows = $input['updates'] ?? [];
        if (empty($rows)) { echo json_encode(['success' => true, 'saved' => 0]); break; }
        $stmt = $pdo->prepare("
            UPDATE employees
            SET dubbot_enrolled = ?, dubbot_checked_at = SYSUTCDATETIME()
            WHERE id = ?
        ");
        $saved = 0;
        foreach ($rows as $r) {
            $empId = (int)($r['emp_id'] ?? 0);
            if (!$empId) continue;
            $stmt->execute([(int)(bool)($r['enrolled'] ?? false), $empId]);
            $saved++;
        }
        echo json_encode(['success' => true, 'saved' => $saved]);
        break;

    // ── Add a new site row ────────────────────────────────────────────────
    case 'add_site':
        $url = trim($input['url'] ?? '');
        if ($url === '') { echo json_encode(['error' => 'URL is required']); break; }
        $pdo->prepare("INSERT INTO sites (url) VALUES (?)")->execute([$url]);
        echo json_encode(['success' => true, 'id' => (int)$pdo->lastInsertId()]);
        break;

    // ── Activate or deactivate a site ────────────────────────────────────
    case 'toggle_site_active':
        $siteId   = (int)($input['site_id']   ?? 0);
        $isActive = (int)(bool)($input['is_active'] ?? 1);
        if (!$siteId) { echo json_encode(['error' => 'Invalid site ID']); break; }
        $pdo->prepare("UPDATE sites SET is_active = ? WHERE id = ?")
            ->execute([$isActive, $siteId]);
        echo json_encode(['success' => true]);
        break;

    // ── Delete a site and all directly linked data ────────────────────────
    case 'delete_site':
        $siteId = (int)($input['site_id'] ?? 0);
        if (!$siteId) { echo json_encode(['error' => 'Invalid site ID']); break; }
        // Verify it exists
        $check = $pdo->prepare("SELECT id FROM sites WHERE id = ?");
        $check->execute([$siteId]);
        if (!$check->fetch()) { echo json_encode(['error' => 'Site not found']); break; }
        // Delete child records first to avoid FK constraint errors
        $pdo->prepare("DELETE FROM site_roles   WHERE site_id = ?")->execute([$siteId]);
        $pdo->prepare("DELETE FROM dubbot_stats WHERE site_id = ?")->execute([$siteId]);
        $pdo->prepare("DELETE FROM sites        WHERE id      = ?")->execute([$siteId]);
        echo json_encode(['success' => true]);
        break;

    default:
        echo json_encode(['error' => 'Unknown action']);

} } catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
