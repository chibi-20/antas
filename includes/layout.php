<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

const STATUS_LABELS = [
    'not_started' => 'Not Started',
    'in_progress' => 'In Progress',
    'submitted_for_review' => 'Submitted for Review',
    'returned_for_revision' => 'Returned for Revision',
    'published' => 'Published',
    // Not a real submission_status value — a display-only overlay headteacher/dashboard.php
    // uses in place of 'published' for a term that currently has a pending grade_edit_requests
    // row, so a Head Teacher sees it needs action without opening every card to find out.
    'edit_requested' => 'Request for Edit',
];

const STATUS_CLASSES = [
    'not_started' => 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    'in_progress' => 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    'submitted_for_review' => 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
    'returned_for_revision' => 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300',
    'published' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
    'edit_requested' => 'bg-violet-100 text-violet-700 dark:bg-violet-900/30 dark:text-violet-300',
];

// Fixed reasons a teacher can give for a below-75 term grade (term_grade_fail_reasons.reason).
const FAIL_REASON_LABELS = [
    'low_scores' => 'Low scores across most components (WW/PT/QA)',
    'missing_pt' => 'Missing or incomplete performance tasks/projects',
    'missing_qa' => 'Missing or failed quarterly assessment',
    'absences' => 'Excessive absences (below attendance requirement)',
    'noncompliance_modular' => 'Non-compliance with modular/take-home requirements',
    'no_remediation' => 'Did not undergo or complete remediation/intervention',
    'behavioral' => 'Behavioral/conduct issue affecting compliance',
    'health_absences' => 'Health-related absences affecting completion',
    'personal_family' => 'Personal/family circumstances affecting submission',
    'other' => 'Other (specify)',
];

function status_badge(?string $status): string
{
    $status = $status ?? 'not_started';
    $label = STATUS_LABELS[$status] ?? $status;
    $classes = STATUS_CLASSES[$status] ?? 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300';
    return '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ' . $classes . '">' . htmlspecialchars($label) . '</span>';
}

/** Shared line-icon set (simple stroke primitives) used across dashboards/quick links/cards. */
function icon_paths(string $name): string
{
    return match ($name) {
        'students' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.5 3-6 7-6s7 2.5 7 6"/>',
        'sections' => '<line x1="4" y1="7" x2="20" y2="7"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="17" x2="20" y2="17"/>',
        'subjects' => '<path d="M4 5c0-1 .8-1.5 2-1.5h6v15H6c-1.2 0-2 .5-2 1.5V5z"/><path d="M20 5c0-1-.8-1.5-2-1.5h-6v15h6c1.2 0 2 .5 2 1.5V5z"/>',
        'teachers' => '<rect x="3" y="8" width="18" height="11" rx="2"/><path d="M8 8V6c0-1.1.9-2 2-2h4c1.1 0 2 .9 2 2v2"/>',
        'clock' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3.5 2"/>',
        'check' => '<circle cx="12" cy="12" r="8.5"/><path d="M8.5 12.5l2.5 2.5 5-5.5"/>',
        'search' => '<circle cx="10" cy="10" r="6"/><line x1="16" y1="16" x2="21" y2="21"/>',
        'bell' => '<path d="M12 3a5 5 0 0 0-5 5v3.5c0 .8-.3 1.6-.9 2.2L5 15h14l-1.1-1.3c-.6-.6-.9-1.4-.9-2.2V8a5 5 0 0 0-5-5z"/><path d="M9.5 18a2.5 2.5 0 0 0 5 0"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/><line x1="8" y1="3" x2="8" y2="7"/><line x1="16" y1="3" x2="16" y2="7"/>',
        'chevron-right' => '<path d="M9 6l6 6-6 6"/>',
        'map-pin' => '<path d="M12 21s7-6.5 7-11a7 7 0 1 0-14 0c0 4.5 7 11 7 11z"/><circle cx="12" cy="10" r="2.5"/>',
        'compass' => '<circle cx="12" cy="12" r="9"/><path d="M15 9l-2 5-5 2 2-5z"/>',
        'bank' => '<path d="M3 10l9-6 9 6"/><line x1="4" y1="10" x2="20" y2="10"/><line x1="5" y1="10" x2="5" y2="19"/><line x1="9" y1="10" x2="9" y2="19"/><line x1="15" y1="10" x2="15" y2="19"/><line x1="19" y1="10" x2="19" y2="19"/><line x1="3" y1="20" x2="21" y2="20"/>',
        'flag' => '<line x1="5" y1="3" x2="5" y2="21"/><path d="M5 4h11l-2.5 4L16 12H5"/>',
        'ship' => '<path d="M4 15l1.5 5h13L20 15"/><path d="M6 15V8h12v7"/><line x1="12" y1="3" x2="12" y2="8"/><path d="M12 3l4 2"/>',
        'building' => '<rect x="6" y="3" width="12" height="18"/><rect x="9" y="7" width="2" height="2"/><rect x="13" y="7" width="2" height="2"/><rect x="9" y="12" width="2" height="2"/><rect x="13" y="12" width="2" height="2"/><rect x="10" y="17" width="4" height="4"/>',
        'star' => '<path d="M12 3l2.6 5.8 6.4.6-4.8 4.3 1.4 6.3L12 16.9 6.4 20l1.4-6.3L3 9.4l6.4-.6z"/>',
        'clipboard' => '<rect x="6" y="4" width="12" height="16" rx="1"/><rect x="9" y="2" width="6" height="4" rx="1"/><line x1="9" y1="10" x2="15" y2="10"/><line x1="9" y1="13" x2="15" y2="13"/><line x1="9" y1="16" x2="13" y2="16"/>',
        'arrow-right' => '<line x1="4" y1="12" x2="20" y2="12"/><path d="M14 6l6 6-6 6"/>',
        'lock' => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'shield' => '<path d="M12 3l7 3v6c0 5-3.5 8-7 9-3.5-1-7-4-7-9V6z"/>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off' => '<path d="M3 3l18 18"/><path d="M10.6 5.2A10.6 10.6 0 0 1 12 5c6.5 0 10 7 10 7a15.6 15.6 0 0 1-3.1 4.1M6.4 6.4A15.6 15.6 0 0 0 2 12s3.5 7 10 7c1.4 0 2.7-.3 3.9-.8"/><path d="M9.5 9.5a3 3 0 0 0 4.2 4.2"/>',
        'graduation-cap' => '<path d="M12 4L3 8l9 4 9-4-9-4z"/><path d="M6 10.5V15c0 1.5 2.7 3 6 3s6-1.5 6-3v-4.5"/><path d="M21 8v5"/>',
        'download' => '<path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M5 21h14"/>',
        'trash' => '<path d="M4 7h16"/><path d="M6 7l1 13a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-13"/><path d="M9 7V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3"/>',
        'send' => '<path d="M4 4l17 8-17 8 4-8-4-8z"/>',
        'moon' => '<path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5z"/>',
        'sun' => '<circle cx="12" cy="12" r="4.5"/><path d="M12 3v2M12 19v2M4.2 4.2l1.4 1.4M18.4 18.4l1.4 1.4M3 12h2M19 12h2M4.2 19.8l1.4-1.4M18.4 5.6l1.4-1.4"/>',
        default => '',
    };
}

function icon_svg(string $name, string $class = 'w-5 h-5'): string
{
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="' . htmlspecialchars($class) . '">' . icon_paths($name) . '</svg>';
}

/** Deterministic pastel-on-solid color pair for an avatar, based on user id. */
function avatar_color(int $userId): string
{
    $palette = ['bg-indigo-600', 'bg-violet-600', 'bg-blue-600', 'bg-emerald-600', 'bg-amber-600', 'bg-rose-600', 'bg-teal-600'];
    return $palette[$userId % count($palette)];
}

function avatar_initials(string $fullName): string
{
    $words = preg_split('/\s+/', trim($fullName));
    $words = array_values(array_filter($words, fn($w) => $w !== ''));
    if (!$words) {
        return '?';
    }
    $first = mb_strtoupper(mb_substr($words[0], 0, 1));
    $last = count($words) > 1 ? mb_strtoupper(mb_substr($words[count($words) - 1], 0, 1)) : '';
    return $first . $last;
}

/**
 * Every non-admin account is a Subject Teacher (base capability). Adviser and Head
 * Teacher nav sections appear on top of that only when the account actually holds those
 * capabilities right now (sections.adviser_id / head_teacher_assignments) — they are not
 * separate exclusive roles, since a real person is very often both at once.
 */
/**
 * The sidebar is a list of groups so related pages sit together (e.g. Sections, Students and
 * Majors all under "Students & Sections"). A group with a null label renders as plain links
 * with no heading. Each labelled group collapses; the one holding the current page is always
 * open (see render_header()).
 *
 * @return array<int, array{key: string, label: ?string, items: array<string, string>}>
 */
function nav_items(array $user): array
{
    if ($user['role'] === 'admin') {
        return [
            ['key' => 'overview', 'label' => null, 'items' => [
                'Dashboard' => 'admin/dashboard.php',
                'Reporting' => 'admin/reporting.php',
            ]],
            ['key' => 'students', 'label' => 'Students & Sections', 'items' => [
                'Sections' => 'admin/sections.php',
                'Students' => 'admin/students.php',
                'Majors' => 'admin/majors.php',
            ]],
            ['key' => 'teachers', 'label' => 'Teachers', 'items' => [
                'Users' => 'admin/users.php',
                'Assignments' => 'admin/assignments.php',
                'Head Teachers' => 'admin/head_teachers.php',
            ]],
            ['key' => 'grading', 'label' => 'Grading Setup', 'items' => [
                'Subjects' => 'admin/subjects.php',
                'Weight Profiles' => 'admin/weight_profiles.php',
                'Remarks' => 'admin/remarks.php',
            ]],
            ['key' => 'school', 'label' => 'School Setup', 'items' => [
                'School Years' => 'admin/school_years.php',
                'Grade Levels' => 'admin/grade_levels.php',
            ]],
        ];
    }

    $groups = [];
    $teaching = ['My Classes' => 'teacher/index.php'];
    $pdo = db();

    $claimStmt = $pdo->prepare('SELECT 1 FROM claim_eligibility WHERE teacher_id = ? AND is_active = 1 LIMIT 1');
    $claimStmt->execute([$user['id']]);
    if ($claimStmt->fetchColumn()) {
        $teaching['Claim a Class'] = 'teacher/claim.php';
    }
    $groups[] = ['key' => 'teaching', 'label' => 'Teaching', 'items' => $teaching];

    $htStmt = $pdo->prepare('SELECT 1 FROM head_teacher_assignments WHERE head_teacher_id = ? AND is_active = 1 LIMIT 1');
    $htStmt->execute([$user['id']]);
    if ($htStmt->fetchColumn()) {
        $groups[] = ['key' => 'headteacher', 'label' => 'Head Teacher', 'items' => ['Review Dashboard' => 'headteacher/dashboard.php']];
    }

    $advStmt = $pdo->prepare('SELECT id FROM sections WHERE adviser_id = ? AND is_active = 1 ORDER BY id LIMIT 2');
    $advStmt->execute([$user['id']]);
    $advisedSections = $advStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($advisedSections) {
        // These pages need a section_id — link straight to it when there's exactly one section
        // to disambiguate; with more than one, send them to the section picker instead of
        // guessing, since a plain link to e.g. consolidated.php with no section_id 403s.
        $items = ['My Section' => 'adviser/index.php'];
        if (count($advisedSections) === 1) {
            $sid = $advisedSections[0];
            $items['Consolidated Grades'] = 'adviser/consolidated.php?section_id=' . $sid;
            $items['Ranking'] = 'adviser/ranking.php?section_id=' . $sid;
            $items['At Risk'] = 'adviser/at_risk.php?section_id=' . $sid;
            $items['Card Slips'] = 'adviser/card_slips.php?section_id=' . $sid;
            $items['Remarks'] = 'adviser/remarks.php?section_id=' . $sid;
        } else {
            $items['Consolidated Grades'] = 'adviser/index.php';
            $items['Ranking'] = 'adviser/index.php';
            $items['At Risk'] = 'adviser/index.php';
            $items['Card Slips'] = 'adviser/index.php';
            $items['Remarks'] = 'adviser/index.php';
        }
        $groups[] = ['key' => 'adviser', 'label' => 'Advisory', 'items' => $items];
    }

    // A plain teacher with nothing but "My Classes" doesn't need a heading over one link.
    if (count($groups) === 1) {
        $groups[0]['label'] = null;
    }
    return $groups;
}

/**
 * Which nav path the current request belongs to, so the sidebar can highlight it and keep its
 * group open. Pages reached from another page (imports, bulk assign, the class record) count
 * as their parent page.
 */
function current_nav_path(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $parts = explode('/', trim($script, '/'));
    $path = implode('/', array_slice($parts, -2));
    $aliases = [
        'admin/import_sections.php' => 'admin/sections.php',
        'admin/import_students.php' => 'admin/students.php',
        'admin/import_teachers.php' => 'admin/users.php',
        'admin/bulk_assign.php' => 'admin/assignments.php',
        'teacher/class_record.php' => 'teacher/index.php',
        'teacher/request_edit.php' => 'teacher/index.php',
    ];
    if (str_starts_with($path, 'headteacher/')) {
        return 'headteacher/dashboard.php';
    }
    return $aliases[$path] ?? $path;
}

/**
 * The read side of the `notifications` table for the top-bar bell (includes/helpers.php's
 * notify() is the write side, called from the exact action that causes each event: publish or
 * return in headteacher/review.php, submit for review in teacher/class_record.php, request an
 * edit in teacher/request_edit.php) — a teacher sees their own "Published"/"Returned for
 * revision" items plus, if they supervise anything, "Submitted for review"/"Edit request"
 * items for whatever they supervise, all in one list, newest first. Each row's 'read' flag
 * drives the dropdown's unread dot; notification_count() below is just how many are unread.
 *
 * Admin is the one exception: no events are ever written for admin (fanning every submission
 * out to every admin account would be noisy and wasn't asked for) — admin keeps the same live
 * school-wide "still awaiting review" backlog this bell always showed. Its read state is a
 * single timestamp (users.notifications_seen_at, set whenever the bell is opened): anything
 * submitted after it is unread, so the badge only reappears when something new comes in.
 *
 * @return array<int, array{id: ?int, type: string, label: string, detail: string, time: ?string, href: string, read: bool}>
 */
function get_notifications(array $user, int $limit = 20): array
{
    $pdo = db();
    $year = active_school_year();
    if (!$year) {
        return [];
    }

    if ($user['role'] === 'admin') {
        $stmt = $pdo->prepare("SELECT sst.id AS sst_id, ss.term, ss.submitted_at, sub.subject_name, gl.name AS grade_level, sec.section_name, u.full_name AS teacher_name
            FROM submission_status ss
            JOIN section_subject_teachers sst ON sst.id = ss.section_subject_teacher_id
            JOIN subjects sub ON sub.id = sst.subject_id
            JOIN sections sec ON sec.id = sst.section_id
            JOIN grade_levels gl ON gl.id = sec.grade_level_id
            JOIN users u ON u.id = sst.teacher_id
            WHERE ss.status = 'submitted_for_review' AND sst.school_year_id = ?
            ORDER BY ss.submitted_at DESC LIMIT $limit");
        $stmt->execute([$year['id']]);
        $seenAt = notifications_seen_at((int) $user['id']);
        $notifications = [];
        foreach ($stmt->fetchAll() as $row) {
            $notifications[] = [
                'id' => null,
                'type' => 'submitted_for_review',
                'label' => 'Awaiting review',
                'detail' => $row['teacher_name'] . ' · ' . $row['subject_name'] . ' · ' . $row['grade_level'] . ' - ' . $row['section_name'] . ' · Term ' . $row['term'],
                'time' => $row['submitted_at'],
                // Admin can't open the Head Teacher review page (reviewing is the assigned Head
                // Teacher's job only), so this is informational and lands on the admin dashboard.
                'href' => url('/admin/dashboard.php'),
                'read' => $seenAt !== null && $row['submitted_at'] !== null && $row['submitted_at'] <= $seenAt,
            ];
        }
        return $notifications;
    }

    $stmt = $pdo->prepare("SELECT id, type, detail, href, created_at, read_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT $limit");
    $stmt->execute([$user['id']]);
    $labels = [
        'published' => 'Published',
        'returned_for_revision' => 'Returned for revision',
        'submitted_for_review' => 'Submitted for review',
        'edit_request' => 'Edit request',
        'section_grade_published' => 'Grade published',
    ];
    $notifications = [];
    foreach ($stmt->fetchAll() as $row) {
        $notifications[] = [
            'id' => (int) $row['id'],
            'type' => $row['type'],
            'label' => $labels[$row['type']] ?? $row['type'],
            'detail' => $row['detail'],
            'time' => $row['created_at'],
            'href' => $row['href'],
            'read' => $row['read_at'] !== null,
        ];
    }
    return $notifications;
}

/**
 * Unread count for the top-bar badge — goes to zero the moment the bell is opened (see
 * mark_notifications_read()). Admin's is how many backlog items were submitted since they
 * last opened it; everyone else's is how many of their own persisted notifications are unread.
 */
function notifications_seen_at(int $userId): ?string
{
    $stmt = db()->prepare('SELECT notifications_seen_at FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $seen = $stmt->fetchColumn();
    return $seen ?: null;
}

function notification_count(array $user): int
{
    if ($user['role'] === 'admin') {
        $year = active_school_year();
        if (!$year) {
            return 0;
        }
        $stmt = db()->prepare("SELECT COUNT(*) FROM submission_status ss
            JOIN section_subject_teachers sst ON sst.id = ss.section_subject_teacher_id
            WHERE ss.status = 'submitted_for_review' AND sst.school_year_id = ?
              AND (? IS NULL OR ss.submitted_at > ?)");
        $seenAt = notifications_seen_at((int) $user['id']);
        $stmt->execute([$year['id'], $seenAt, $seenAt]);
        return (int) $stmt->fetchColumn();
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
    $stmt->execute([$user['id']]);
    return (int) $stmt->fetchColumn();
}

function render_header(string $title, ?string $subtitle = null): void
{
    $user = current_user();
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($title) ?> · TAPAT</title>
<script>
// Applied before Tailwind/CSS load so there's never a flash of the wrong theme on first
// paint. Falls back to the OS preference on a first visit (no stored choice yet).
(function () {
  try {
    var stored = localStorage.getItem('theme');
    var dark = stored ? stored === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
    document.documentElement.classList.toggle('dark', dark);
  } catch (e) {}
})();
</script>
<script src="https://cdn.tailwindcss.com"></script>
<script>
tailwind.config = {
  darkMode: 'class',
  theme: {
    extend: {
      colors: { accent: { 50:'#eef2ff',100:'#e0e7ff',500:'#6366f1',600:'#4f46e5',700:'#4338ca' } }
    }
  }
}
</script>
<link rel="stylesheet" href="<?= htmlspecialchars(versioned_url('/assets/css/app.css')) ?>">
</head>
<body class="bg-slate-50 dark:bg-slate-900 text-slate-800 dark:text-slate-100 min-h-screen no-print">
<?php if ($user): ?>
<?php $notifications = get_notifications($user); $notifCount = notification_count($user); ?>
<div class="flex min-h-screen">
  <!-- Phones/small tablets: the sidebar is an off-canvas drawer opened by the ☰ button in the top
       bar (see initSideDrawer in app.js). From lg up it's the usual always-visible column. -->
  <div id="side-backdrop" class="hidden fixed inset-0 z-40 bg-slate-900/40 lg:hidden no-print" aria-hidden="true"></div>
  <aside id="side-drawer" class="w-64 bg-white dark:bg-slate-800 border-r border-slate-200 dark:border-slate-700 flex-shrink-0 no-print flex flex-col h-screen fixed inset-y-0 left-0 z-50 -translate-x-full transition-transform duration-200 lg:sticky lg:top-0 lg:translate-x-0 lg:transition-none">
    <div class="px-5 py-4 border-b border-slate-200 dark:border-slate-700 flex items-start justify-between">
      <div>
        <div class="font-semibold text-accent-700 dark:text-accent-300 text-lg">TAPAT</div>
        <div class="text-xs text-slate-500 dark:text-slate-400">Grade Consolidation System</div>
      </div>
      <button type="button" id="side-close" class="lg:hidden -mr-2 p-2 rounded-lg text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-700" aria-label="Close menu">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" class="w-5 h-5"><path d="M6 6l12 12M18 6L6 18"/></svg>
      </button>
    </div>
    <nav id="side-nav" class="px-3 py-4 space-y-1 flex-1 overflow-y-auto">
      <?php
        $currentNav = current_nav_path();
        $activeShown = false;
        $navLink = function (string $label, string $path, bool $indent) use ($currentNav, &$activeShown): string {
            // Several adviser links fall back to the same section picker — only light up the first.
            $active = !$activeShown && parse_url($path, PHP_URL_PATH) === $currentNav;
            $activeShown = $activeShown || $active;
            $cls = $active
                ? 'bg-accent-50 dark:bg-slate-700 text-accent-700 dark:text-white'
                : 'text-slate-600 dark:text-slate-300 hover:bg-accent-50 dark:hover:bg-accent-900/30 hover:text-accent-700 dark:hover:text-accent-300';
            return '<a href="' . htmlspecialchars(url($path)) . '"' . ($active ? ' aria-current="page"' : '')
                . ' class="block ' . ($indent ? 'pl-6 pr-3 py-1.5' : 'px-3 py-2') . ' rounded-lg text-sm font-medium ' . $cls . '">'
                . htmlspecialchars($label) . '</a>';
        };
      ?>
      <?php foreach (nav_items($user) as $group): ?>
        <?php if ($group['label'] === null): ?>
          <?php foreach ($group['items'] as $label => $path): ?><?= $navLink($label, $path, false) ?><?php endforeach; ?>
        <?php else:
          $holdsCurrent = in_array($currentNav, array_map(fn($p) => parse_url($p, PHP_URL_PATH), $group['items']), true);
        ?>
          <details class="nav-group pt-2" data-nav-group="<?= htmlspecialchars($group['key']) ?>"<?= $holdsCurrent ? ' open data-nav-current="1"' : '' ?> data-nav-default="<?= $user['role'] === 'admin' ? 'closed' : 'open' ?>">
            <summary class="flex items-center justify-between px-3 py-1.5 rounded-lg cursor-pointer select-none list-none text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 hover:text-slate-600 dark:hover:text-slate-300">
              <span><?= htmlspecialchars($group['label']) ?></span>
              <span class="nav-chevron transition-transform"><?= icon_svg('chevron-right', 'w-3.5 h-3.5') ?></span>
            </summary>
            <div class="mt-0.5 space-y-0.5">
              <?php foreach ($group['items'] as $label => $path): ?><?= $navLink($label, $path, true) ?><?php endforeach; ?>
            </div>
          </details>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
    <script>
    // Groups remember being opened/closed per browser; the group holding the current page is
    // always open. Runs inline, before first paint, so there's no flash of collapsed groups.
    (function () {
      document.querySelectorAll('#side-nav details[data-nav-group]').forEach(function (d) {
        var key = 'nav-group:' + d.dataset.navGroup;
        if (!d.dataset.navCurrent) {
          var stored = null;
          try { stored = localStorage.getItem(key); } catch (e) {}
          d.open = (stored || d.dataset.navDefault) === 'open';
        }
        // Only a click on the heading is remembered — not the automatic opening of the group
        // that holds the current page.
        d.querySelector('summary').addEventListener('click', function () {
          try { localStorage.setItem(key, d.open ? 'closed' : 'open'); } catch (e) {}
        });
      });
    })();
    </script>
    <div class="px-3 py-4 border-t border-slate-200 dark:border-slate-700">
      <div class="px-3 text-sm text-slate-700 dark:text-slate-200 font-medium"><?= htmlspecialchars($user['full_name']) ?></div>
      <div class="px-3 text-xs text-slate-400 dark:text-slate-500 mb-2"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $user['role']))) ?></div>
      <button type="button" id="theme-toggle" class="flex items-center gap-2 w-full px-3 py-2 rounded-lg text-sm text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700">
        <span class="dark:hidden"><?= icon_svg('moon', 'w-4 h-4') ?></span>
        <span class="hidden dark:inline"><?= icon_svg('sun', 'w-4 h-4') ?></span>
        <span class="dark:hidden">Dark mode</span>
        <span class="hidden dark:inline">Light mode</span>
      </button>
      <a href="<?= htmlspecialchars(url('/logout.php')) ?>" class="block px-3 py-2 rounded-lg text-sm text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-900/30">Log out</a>
    </div>
  </aside>
  <div class="flex-1 flex flex-col min-w-0">
    <header class="sticky top-0 z-30 lg:static flex items-center gap-2 sm:gap-4 px-3 sm:px-6 lg:px-8 py-2.5 sm:py-3 bg-white dark:bg-slate-800 border-b border-slate-200 dark:border-slate-700 no-print">
      <button type="button" id="side-open" class="lg:hidden p-2 -ml-1 rounded-lg text-slate-500 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700" aria-label="Open menu" aria-controls="side-drawer" aria-expanded="false">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" class="w-6 h-6"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
      </button>
      <a href="<?= htmlspecialchars(url('/index.php')) ?>" id="mobile-brand" class="sm:hidden font-semibold text-accent-700 dark:text-accent-300">TAPAT</a>
      <!-- On phones the search box is tucked behind an icon (search-toggle) to leave room. -->
      <div id="page-search-wrap" class="hidden sm:block relative flex-1 max-w-md">
        <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-slate-500"><?= icon_svg('search', 'w-4 h-4') ?></span>
        <input type="text" id="page-search" placeholder="Search this page…" class="w-full pl-9 pr-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-100 rounded-full focus:outline-none focus:ring-2 focus:ring-accent-500 focus:bg-white dark:focus:bg-slate-900">
      </div>
      <div class="flex items-center gap-3 ml-auto">
        <button type="button" id="search-toggle" class="sm:hidden p-2 rounded-lg text-slate-400 dark:text-slate-500 hover:text-slate-600 dark:hover:text-slate-300" aria-label="Search this page">
          <?= icon_svg('search', 'w-5 h-5') ?>
        </button>
        <div class="relative">
          <button type="button" id="notif-bell-btn" aria-haspopup="true" aria-expanded="false"
            data-csrf="<?= htmlspecialchars(csrf_token()) ?>" data-mark-read-url="<?= htmlspecialchars(url('/mark_notifications_read.php')) ?>"
            class="relative block text-slate-400 dark:text-slate-500 hover:text-slate-600 dark:hover:text-slate-300">
            <?= icon_svg('bell', 'w-5 h-5') ?>
            <?php if ($notifCount > 0): ?>
            <span id="notif-badge" class="absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 flex items-center justify-center rounded-full bg-rose-500 text-white text-[10px] font-semibold"><?= $notifCount > 9 ? '9+' : $notifCount ?></span>
            <?php endif; ?>
          </button>
          <div id="notif-panel" class="hidden fixed left-3 right-3 top-14 sm:absolute sm:left-auto sm:right-0 sm:top-full sm:w-80 mt-2 max-h-[70vh] sm:max-h-96 overflow-y-auto bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg z-50">
            <div class="px-4 py-3 border-b border-slate-100 dark:border-slate-700 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wide">Notifications</div>
            <?php
              $notifColors = [
                  'published' => ['bg-emerald-500', 'text-emerald-600 dark:text-emerald-400'],
                  'returned_for_revision' => ['bg-rose-500', 'text-rose-600 dark:text-rose-400'],
                  'submitted_for_review' => ['bg-amber-500', 'text-amber-600 dark:text-amber-400'],
                  'edit_request' => ['bg-violet-500', 'text-violet-600 dark:text-violet-400'],
                  'section_grade_published' => ['bg-sky-500', 'text-sky-600 dark:text-sky-400'],
              ];
            ?>
            <?php if (!$notifications): ?>
            <div class="px-4 py-6 text-center text-sm text-slate-400 dark:text-slate-500">You're all caught up.</div>
            <?php else: ?>
              <?php foreach ($notifications as $n): [$dotClass, $labelClass] = $notifColors[$n['type']] ?? ['bg-slate-400', 'text-slate-500 dark:text-slate-400']; ?>
              <a href="<?= htmlspecialchars($n['href']) ?>" class="block px-4 py-3 border-b border-slate-50 dark:border-slate-700/50 last:border-0 hover:bg-slate-50 dark:hover:bg-slate-700/50 <?= $n['read'] ? '' : 'bg-accent-50/60 dark:bg-accent-900/20' ?>">
                <div class="flex items-center gap-2 mb-0.5">
                  <span class="w-1.5 h-1.5 rounded-full flex-shrink-0 <?= $dotClass ?>"></span>
                  <span class="text-xs font-semibold <?= $labelClass ?>"><?= htmlspecialchars($n['label']) ?></span>
                  <?php if (!$n['read']): ?><span class="w-1.5 h-1.5 rounded-full bg-accent-500 ml-auto flex-shrink-0" aria-label="Unread"></span><?php endif; ?>
                </div>
                <div class="text-sm text-slate-700 dark:text-slate-200"><?= htmlspecialchars($n['detail']) ?></div>
                <?php if ($n['time']): ?><div class="text-[11px] text-slate-400 dark:text-slate-500 mt-0.5"><?= htmlspecialchars(date('M j, g:i A', strtotime($n['time']))) ?></div><?php endif; ?>
              </a>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
        <div class="hidden sm:flex items-center gap-1.5 px-3 py-1.5 bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-full text-xs text-slate-500 dark:text-slate-400">
          <?= icon_svg('calendar', 'w-3.5 h-3.5') ?>
          <?= htmlspecialchars(date('F j, Y')) ?>
        </div>
        <div class="relative">
          <div class="w-9 h-9 rounded-full <?= avatar_color((int) $user['id']) ?> text-white flex items-center justify-center text-xs font-semibold"><?= htmlspecialchars(avatar_initials($user['full_name'])) ?></div>
          <span class="absolute bottom-0 right-0 w-2.5 h-2.5 rounded-full bg-emerald-500 border-2 border-white dark:border-slate-800"></span>
        </div>
      </div>
    </header>
    <main class="flex-1 p-4 sm:p-6 lg:p-8 relative overflow-hidden">
      <div class="deco-blob" aria-hidden="true"></div>
      <div class="relative">
        <h1 class="text-xl sm:text-2xl font-semibold text-slate-800 dark:text-slate-100"><?= htmlspecialchars($title) ?></h1>
        <?php if ($subtitle): ?><p class="text-sm text-slate-500 dark:text-slate-400 mt-1 mb-6"><?= htmlspecialchars($subtitle) ?></p><?php else: ?><div class="mb-6"></div><?php endif; ?>
<?php else: ?>
  <main class="flex-1">
<?php endif; ?>
    <?php foreach (flash_take() as $flash): ?>
      <div class="mb-4 mx-auto max-w-md px-4 py-3 rounded-lg text-sm <?= $flash['type'] === 'error' ? 'bg-rose-50 dark:bg-rose-900/30 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-800' : 'bg-emerald-50 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800' ?>">
        <?= nl2br(htmlspecialchars($flash['message'])) ?>
      </div>
    <?php endforeach; ?>
    <?php
}

function render_footer(): void
{
    $user = current_user();
    ?>
    <?php if ($user): ?>
        <footer class="mt-10 pt-4 border-t border-slate-200 dark:border-slate-700 text-center text-[11px] text-slate-400 dark:text-slate-500 leading-relaxed no-print">
          <div class="font-semibold text-slate-500 dark:text-slate-400">PROJECT TAPAT</div>
          <div>Teacher Assessment, Performance Aggregation and Tracking System</div>
          <div class="italic">&ldquo;Tapat na Marka, Maayos na Proseso, Maaasahang Resulta.&rdquo;</div>
          <div class="mt-1">Created by: Jay Mar V. Canturia, Teacher I</div>
        </footer>
      </div>
    <?php endif; ?>
  </main>
<?php if ($user): ?>
  </div>
</div>
<?php endif; ?>
<script src="<?= htmlspecialchars(versioned_url('/assets/js/app.js')) ?>"></script>
</body>
</html>
    <?php
}
