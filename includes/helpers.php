<?php
declare(strict_types=1);

require_once __DIR__ . '/gradeCalc.php';

function h($value): string
{
    return htmlspecialchars((string) $value);
}

/** The domain-based record's Written Work / Performance Task columns: [type, domain, name, highest, sort]. */
function domain_template_rows(): array
{
    $rows = [];
    foreach (DOMAIN_LAYOUT as $type => $domains) {
        $sort = 1;
        foreach ($domains as $domain => $cfg) {
            for ($n = 1; $n <= $cfg['items']; $n++) {
                // e.g. "WW C1" = Written Work, Cognitive, item 1
                $rows[] = [$type, $domain, "$type {$cfg['code']}$n", 100, $sort++];
            }
        }
    }
    return $rows;
}

const TERM_CONVERSION_LABELS = [
    'convertible' => 'Will switch — Written Work & Performance Task scores cleared, exam scores kept',
    'converted' => 'Switched to the new class record',
    'not_opened' => 'Not opened yet — will use the new class record automatically',
    'already_new' => 'Already on the new class record',
    'submitted' => 'Submitted for review — not changed',
    'published' => 'Published — not changed',
];

/**
 * Whether one class's term can be switched from the standard to the domain-based class record.
 * Anything submitted, published, or EVER published (a published term reopened by an edit
 * request is back to returned_for_revision, but has an edit request on record) is off limits,
 * so published grades can never change this way.
 *
 * @return string a TERM_CONVERSION_LABELS key other than 'converted'
 */
function term_conversion_status(PDO $pdo, int $sstId, int $term): string
{
    $stmt = $pdo->prepare('SELECT status FROM submission_status WHERE section_subject_teacher_id = ? AND term = ?');
    $stmt->execute([$sstId, $term]);
    $status = $stmt->fetchColumn();
    if ($status === 'published') {
        return 'published';
    }
    if ($status === 'submitted_for_review') {
        return 'submitted';
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM grade_edit_requests WHERE section_subject_teacher_id = ? AND term = ?');
    $stmt->execute([$sstId, $term]);
    if ((int) $stmt->fetchColumn() > 0) {
        return 'published';
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(domain IS NOT NULL), 0) AS with_domain FROM assessment_items WHERE section_subject_teacher_id = ? AND term = ?');
    $stmt->execute([$sstId, $term]);
    $counts = $stmt->fetch();
    if ((int) $counts['total'] === 0) {
        return 'not_opened';
    }
    return (int) $counts['with_domain'] > 0 ? 'already_new' : 'convertible';
}

/**
 * Switches one class's term to the domain-based class record by starting its Written Work and
 * Performance Task over in the new layout (their columns and scores are removed). Exams and
 * their scores are kept — both records share ST1/ST2/TE. Does nothing unless
 * term_conversion_status() says 'convertible'.
 *
 * @return string 'converted', or the term_conversion_status() reason it was left alone
 */
function convert_term_to_domains(PDO $pdo, int $sstId, int $term): string
{
    $status = term_conversion_status($pdo, $sstId, $term);
    if ($status !== 'convertible') {
        return $status;
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE ss FROM student_scores ss JOIN assessment_items ai ON ai.id = ss.assessment_item_id
            WHERE ai.section_subject_teacher_id = ? AND ai.term = ? AND ai.component_type IN ('WW', 'PT')")->execute([$sstId, $term]);
        $pdo->prepare("DELETE FROM assessment_items WHERE section_subject_teacher_id = ? AND term = ? AND component_type IN ('WW', 'PT')")->execute([$sstId, $term]);
        $insert = $pdo->prepare('INSERT INTO assessment_items (section_subject_teacher_id, term, component_type, domain, item_name, highest_possible_score, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach (domain_template_rows() as [$type, $domain, $name, $highest, $sort]) {
            $insert->execute([$sstId, $term, $type, $domain, $name, $highest, $sort]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    recompute_term_grades_for_assignment($sstId, $term);
    return 'converted';
}

/**
 * Records one notification-bell event for one recipient — the write side of the
 * notifications table (includes/layout.php's get_notifications()/notification_count() are the
 * read side). Called from the exact action handlers that cause each event: publish/return
 * (headteacher/review.php), submit for review (teacher/class_record.php), and request an edit
 * (teacher/request_edit.php). $detail and $href are precomputed by the caller (not
 * recomputed via joins at read time) — a snapshot, same philosophy as grade_edit_history and
 * student_term_remarks, so a notification still reads correctly even if the underlying
 * assignment is later reassigned or deactivated.
 */
function notify(int $userId, string $type, int $sstId, int $sectionId, int $term, string $detail, string $href): void
{
    db()->prepare('INSERT INTO notifications (user_id, type, section_subject_teacher_id, section_id, term, detail, href) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$userId, $type, $sstId, $sectionId, $term, $detail, $href]);
}

/** Clears this user's unread badge — called from mark_notifications_read.php when the bell opens. */
function mark_notifications_read(int $userId): void
{
    db()->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL')->execute([$userId]);
    db()->prepare('UPDATE users SET notifications_seen_at = NOW() WHERE id = ?')->execute([$userId]);
}

/**
 * Every active Head Teacher supervising a subject this school year — used to fan out a
 * "submitted for review" or "edit request" notification to whoever actually needs to act on
 * it (ordinarily one person, but head_teacher_assignments doesn't forbid more than one).
 *
 * @return array<int, array{id: int, full_name: string}>
 */
function head_teachers_for_subject(int $subjectId, int $schoolYearId): array
{
    $stmt = db()->prepare('SELECT u.id, u.full_name FROM head_teacher_assignments hta
        JOIN users u ON u.id = hta.head_teacher_id
        WHERE hta.subject_id = ? AND hta.school_year_id = ? AND hta.is_active = 1');
    $stmt->execute([$subjectId, $schoolYearId]);
    return $stmt->fetchAll();
}

/** @param array<int, array<string, mixed>> $rows */
function select_options(array $rows, string $valueKey, string $labelKey, $selected = null): string
{
    $html = '';
    foreach ($rows as $row) {
        $value = (string) $row[$valueKey];
        $isSelected = $selected !== null && (string) $selected === $value;
        $html .= '<option value="' . h($value) . '"' . ($isSelected ? ' selected' : '') . '>' . h($row[$labelKey]) . '</option>';
    }
    return $html;
}

/**
 * Honor classification off the general average alone, per DepEd Order No. 15 s. 2026 — a
 * single "With Academic Excellence" tier for 90-100, replacing the old three-tier
 * Highest/High/Honor system this used to have. No additional criteria (e.g. no grade below a
 * floor in any subject, no failing marks in conduct) are applied since none were specified.
 */
function honor_classification(?float $average): ?string
{
    if ($average === null) {
        return null;
    }
    return $average >= 90 ? 'With Academic Excellence' : null;
}

/**
 * CSS classes to make a failing grade (below 75, the DepEd passing mark) visually impossible
 * to miss wherever a transmuted grade / final grade / general average is displayed — class
 * record, Head Teacher review, consolidated grades, card slips, ranking. A grade that hasn't
 * been computed yet (null) gets no special styling.
 */
function grade_display_class(?float $grade): string
{
    return $grade !== null && $grade < 75 ? 'text-rose-600 dark:text-rose-400 font-semibold' : '';
}

/**
 * Rounds a grade to a whole number for Consolidated Grades/Card Slips — SF9 (the official
 * DepEd report card) only ever records whole-number grades, and that's the number a teacher
 * actually transcribes, so decimals there are just noise. Per-subject transmuted grades are
 * already always whole (see transmutation_table); this mainly matters for the Final Grade
 * (avg of 3 terms) and General Average, which are real averages and can land on a decimal.
 * Callers should round BEFORE passing to grade_display_class()/grade_descriptor_letter() so
 * the displayed number and its color/descriptor always agree with each other.
 *
 * Untyped param deliberately (not ?float): PDO returns DECIMAL columns as strings, and most
 * callers pass a raw DB fetch result straight through — this casts internally so callers
 * don't each need their own (float) cast first.
 */
function grade_whole($grade): ?int
{
    return $grade === null ? null : (int) round((float) $grade);
}

/**
 * DepEd Order No. 15 s. 2026's Qualitative Descriptors of Numeric Grades (Table 11) — shown
 * alongside a grade on Consolidated Grades/Card Slips, per subject and for the General
 * Average, so a reader sees the qualitative meaning without cross-referencing a separate
 * table. A grade that hasn't been computed yet (null) has no descriptor.
 */
function grade_descriptor(?float $grade): ?string
{
    if ($grade === null) {
        return null;
    }
    if ($grade >= 90) {
        return 'Advancing';
    }
    if ($grade >= 80) {
        return 'Benchmarking';
    }
    if ($grade >= 75) {
        return 'Connecting';
    }
    if ($grade >= 65) {
        return 'Developing';
    }
    return 'Emerging';
}

/** Single-letter form of grade_descriptor() (A-E) for tight table cells — pages that show
 * this must also show the legend (GRADE_DESCRIPTOR_LEGEND) somewhere on the page. */
function grade_descriptor_letter(?float $grade): ?string
{
    $descriptor = grade_descriptor($grade);
    return $descriptor === null ? null : $descriptor[0];
}

const GRADE_DESCRIPTOR_LEGEND = 'A = Advancing (90-100)  ·  B = Benchmarking (80-89)  ·  C = Connecting (75-79)  ·  D = Developing (65-74)  ·  E = Emerging (0-64)';

/**
 * Proficiency Level bands for headteacher/proficiency.php and admin/reporting.php, matching the
 * school's own summary sheet: the same descriptor scale as GRADE_DESCRIPTOR_LEGEND, except
 * Emerging is split into 60-64 vs a separate "At-Risk of Failing" (below 60). That split exists
 * only on these Proficiency Level reports — the A-E letter shown everywhere else still treats
 * 0-64 as one Emerging band, so don't expect these keys to line up with it.
 */
const PL_SECTION_BANDS = [
    ['min' => 90, 'key' => 'advancing', 'label' => 'Advancing', 'range' => '90-100'],
    ['min' => 80, 'key' => 'benchmarking', 'label' => 'Benchmarking', 'range' => '80-89'],
    ['min' => 75, 'key' => 'connecting', 'label' => 'Connecting', 'range' => '75-79'],
    ['min' => 65, 'key' => 'developing', 'label' => 'Developing', 'range' => '65-74'],
    ['min' => 60, 'key' => 'emerging', 'label' => 'Emerging', 'range' => '60-64'],
    ['min' => -1, 'key' => 'at_risk', 'label' => 'At-Risk of Failing', 'range' => 'Below 60'],
];

function pl_section_band(float $grade): string
{
    foreach (PL_SECTION_BANDS as $band) {
        if ($grade >= $band['min']) {
            return $band['key'];
        }
    }
    return 'at_risk';
}

/** Subject ids a Head Teacher supervises this school year (head_teacher_assignments). */
function get_supervised_subject_ids(int $headTeacherId, int $schoolYearId): array
{
    $stmt = db()->prepare('SELECT subject_id FROM head_teacher_assignments WHERE head_teacher_id = ? AND school_year_id = ? AND is_active = 1');
    $stmt->execute([$headTeacherId, $schoolYearId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Every section where at least one of a Head Teacher's supervised subjects is actually
 * taught this school year — the section list behind the Grade Summary/At Risk tabs.
 */
function get_supervised_sections(int $headTeacherId, int $schoolYearId): array
{
    $stmt = db()->prepare('SELECT DISTINCT sec.id, sec.section_name, gl.name AS grade_level, gl.sort_order
        FROM sections sec
        JOIN grade_levels gl ON gl.id = sec.grade_level_id
        JOIN section_subject_teachers sst ON sst.section_id = sec.id AND sst.is_active = 1 AND sst.school_year_id = ?
        JOIN head_teacher_assignments hta ON hta.subject_id = sst.subject_id AND hta.school_year_id = sst.school_year_id
        WHERE hta.head_teacher_id = ? AND hta.is_active = 1 AND sec.is_active = 1
        ORDER BY gl.sort_order, sec.section_name');
    $stmt->execute([$schoolYearId, $headTeacherId]);
    return $stmt->fetchAll();
}

/**
 * Small tab strip shown under render_header() on every Head Teacher dashboard page — these
 * are separate files (not more $_GET branches on headteacher/dashboard.php, which already
 * juggles two views) that read as one dashboard because of this shared strip.
 */
function ht_tab_nav(string $active): string
{
    $tabs = [
        'review' => ['Review Dashboard', 'headteacher/dashboard.php'],
        'grade_summary' => ['Grade Summary', 'headteacher/grade_summary.php'],
        'proficiency' => ['Proficiency Level', 'headteacher/proficiency.php'],
        'at_risk' => ['At Risk', 'headteacher/at_risk.php'],
        'edit_history' => ['Edit History', 'headteacher/edit_history.php'],
    ];
    $html = '<div class="flex gap-1 mb-6 border-b border-slate-200 overflow-x-auto whitespace-nowrap">';
    foreach ($tabs as $key => [$label, $path]) {
        $isActive = $key === $active;
        $classes = $isActive
            ? 'border-accent-600 text-accent-700 font-medium'
            : 'border-transparent text-slate-500 hover:text-slate-700';
        $html .= '<a href="' . h(url('/' . $path)) . '" class="px-3 py-2 text-sm border-b-2 ' . $classes . '">' . h($label) . '</a>';
    }
    $html .= '</div>';
    return $html;
}

function require_active_school_year(): array
{
    $year = active_school_year();
    if (!$year) {
        forbidden('No active school year is set. Ask an admin to mark one active under School Years.');
    }
    return $year;
}

/**
 * Picks which school year an admin list/filter should default to when there's no explicit
 * choice: the active one if set, otherwise the most recent ($schoolYears sorted DESC by
 * year_label). Falling back to 0/null here instead would silently filter a list against a
 * school year that matches nothing — the dropdown looks like it has a year picked, but the
 * query underneath returns zero rows. New school years aren't active until an admin marks
 * one, so this fallback matters every time a new one is created.
 *
 * @param array<int, array<string, mixed>> $schoolYears
 */
function default_school_year_id(array $schoolYears): ?int
{
    foreach ($schoolYears as $sy) {
        if ($sy['is_active']) {
            return (int) $sy['id'];
        }
    }
    return $schoolYears ? (int) $schoolYears[0]['id'] : null;
}

/**
 * Builds the published-only grade matrix for a section/term: which subjects are taught,
 * which students are enrolled, each student's per-subject transmuted grade for every term up
 * through the one requested (gradesByTerm; grades is a current-term-only alias kept for
 * export_csv.php), each student's per-subject final grade once Term 3 is in view (finalGrades
 * — the average of Terms 1-3, only set once all three exist), and each student's overall
 * general average + rank for the requested term from general_average_view (which applies the
 * same published-only filter).
 *
 * Compound subjects (e.g. MAPEH) are taught/reviewed as separate components (e.g.
 * Music-Arts, PE-Health) — both the merged parent AND its individual components appear here,
 * in that order (parent immediately followed by its own children, each flagged 'is_child' =>
 * true so callers can style them as subordinate rows). Only the merged parent ever counts
 * toward the general average/ranking (see effective_term_grades in
 * db/migrations/0008_compound_subjects.sql, unchanged) — children are display-only, callers
 * that build derived reports (e.g. at-risk lists) must skip 'is_child' entries themselves.
 *
 * $subjects is ordered by subjects.sort_order (admin-configurable curriculum order, see
 * admin/subjects.php), not alphabetically.
 */
function get_consolidated_data(int $sectionId, int $schoolYearId, int $term): array
{
    $pdo = db();

    // A subject can now have more than one section_subject_teachers row per section (a
    // different teacher each term, or split by sex — see
    // db/migrations/0011_scoped_teacher_assignments.sql) — filtered here to just the rows
    // relevant to the requested term (term_scope=0 means "every term"). Every matching row is
    // accumulated into that subject's 'assignments' list rather than the old one-row-per-
    // subject assumption, which used to silently let a later row clobber an earlier one.
    $rows = $pdo->prepare('SELECT sst.id AS sst_id, sst.sex_scope, sst.major_id, sub.id AS subject_id, sub.subject_name, sub.subject_code, sub.parent_subject_id, sub.sort_order, ss.status
        FROM section_subject_teachers sst
        JOIN subjects sub ON sub.id = sst.subject_id
        LEFT JOIN submission_status ss ON ss.section_subject_teacher_id = sst.id AND ss.term = ?
        WHERE sst.section_id = ? AND sst.school_year_id = ? AND sst.is_active = 1
          AND (sst.term_scope = 0 OR sst.term_scope = ?)');
    $rows->execute([$term, $sectionId, $schoolYearId, $term]);
    $rows = $rows->fetchAll();

    $subjectMeta = [];
    $assignmentsBySubject = [];
    $mixSstIds = [];
    foreach ($rows as $row) {
        $sid = (int) $row['subject_id'];
        $subjectMeta[$sid] = ['subject_name' => $row['subject_name'], 'subject_code' => $row['subject_code'], 'parent_subject_id' => $row['parent_subject_id'], 'sort_order' => (int) $row['sort_order']];
        $assignmentsBySubject[$sid][] = [
            'sst_id' => (int) $row['sst_id'],
            'sex_scope' => $row['sex_scope'],
            'major_id' => $row['major_id'] !== null ? (int) $row['major_id'] : null,
            'status' => $row['status'] ?? 'not_started',
        ];
        if ($row['sex_scope'] === 'MIX') {
            $mixSstIds[] = (int) $row['sst_id'];
        }
    }

    // subject_assignment_for_student() needs the actual picked roster for a MIX assignment to
    // resolve which student it covers — a MIX row's sex_scope alone can't tell you that.
    $claimedByS = [];
    if ($mixSstIds) {
        $placeholders = implode(',', array_fill(0, count($mixSstIds), '?'));
        $claimsStmt = $pdo->prepare("SELECT section_subject_teacher_id, student_id FROM sst_student_claims WHERE section_subject_teacher_id IN ($placeholders)");
        $claimsStmt->execute($mixSstIds);
        foreach ($claimsStmt->fetchAll() as $claim) {
            $claimedByS[(int) $claim['section_subject_teacher_id']][] = (int) $claim['student_id'];
        }
    }
    foreach ($assignmentsBySubject as $sid => $assignments) {
        foreach ($assignments as $i => $a) {
            if ($a['sex_scope'] === 'MIX') {
                $assignmentsBySubject[$sid][$i]['claimed_student_ids'] = $claimedByS[$a['sst_id']] ?? [];
            }
        }
    }

    $subjects = [];
    $childGroups = [];
    foreach ($subjectMeta as $sid => $meta) {
        $assignments = $assignmentsBySubject[$sid];
        // Published only once EVERY assignment covering this subject/term is published — a
        // sex-split subject (e.g. boys' TLE published, girls' not) is "pending" as a whole
        // for this aggregate; per-student resolution (subject_assignment_for_student()) is
        // what callers actually need for the Pending badge/review link on a specific row.
        $status = count(array_filter($assignments, fn($a) => $a['status'] !== 'published')) === 0 ? 'published' : 'pending';
        $entry = [
            'sst_id' => count($assignments) === 1 ? $assignments[0]['sst_id'] : null,
            'subject_id' => $sid,
            'subject_name' => $meta['subject_name'],
            'subject_code' => $meta['subject_code'],
            'parent_subject_id' => $meta['parent_subject_id'],
            'sort_order' => $meta['sort_order'],
            'status' => $status,
            'assignments' => $assignments,
            'is_child' => $meta['parent_subject_id'] !== null,
        ];
        if ($meta['parent_subject_id'] === null) {
            $subjects[$sid] = $entry;
        } else {
            $childGroups[(int) $meta['parent_subject_id']][] = $entry;
        }
    }
    if ($childGroups) {
        $placeholders = implode(',', array_fill(0, count($childGroups), '?'));
        $parentStmt = $pdo->prepare("SELECT id, subject_name, subject_code, sort_order FROM subjects WHERE id IN ($placeholders)");
        $parentStmt->execute(array_keys($childGroups));
        foreach ($parentStmt->fetchAll() as $parent) {
            $children = $childGroups[(int) $parent['id']];
            usort($children, fn($a, $b) => strcmp($a['subject_name'], $b['subject_name'])); // Music-Arts before PE-Health
            $allPublished = count(array_filter($children, fn($c) => $c['status'] !== 'published')) === 0;
            $subjects[(int) $parent['id']] = [
                'sst_id' => null,
                'subject_id' => (int) $parent['id'],
                'subject_name' => $parent['subject_name'],
                'subject_code' => $parent['subject_code'],
                'parent_subject_id' => null,
                'sort_order' => (int) $parent['sort_order'],
                'status' => $allPublished ? 'published' : 'pending',
                'is_child' => false,
                // No real assignments of its own — its grade is the merged average of its
                // children (recompute_compound_term_grade()); subject_assignment_for_student()
                // falls back to this entry's own 'status' aggregate for a compound parent.
                'assignments' => [],
                'children' => $children,
            ];
        }
    }
    $subjects = array_values($subjects);
    usort($subjects, fn($a, $b) => $a['sort_order'] <=> $b['sort_order'] ?: strcmp($a['subject_name'], $b['subject_name']));

    // Splice each compound parent's children in immediately after it, in curriculum-sorted
    // order — this flat, ordered list is what every caller (Consolidated Grades, Card Slips,
    // At Risk) actually loops over.
    $flatSubjects = [];
    foreach ($subjects as $subject) {
        $children = $subject['children'] ?? [];
        unset($subject['children']);
        $flatSubjects[] = $subject;
        foreach ($children as $child) {
            $flatSubjects[] = $child;
        }
    }
    $subjects = $flatSubjects;

    // Male-then-Female, alphabetical within each — the standard class record roster order.
    $students = $pdo->prepare("SELECT * FROM students WHERE section_id = ? AND is_active = 1 ORDER BY FIELD(sex, 'M', 'F'), full_name");
    $students->execute([$sectionId]);
    $students = $students->fetchAll();

    // Published transmuted grades for every term up through the one being viewed — Term 2/3
    // views show earlier terms alongside the current one (effective_term_grades already
    // resolves compound-subject merging and the publish gate, same as a single-term lookup).
    $gradesByTerm = [];
    for ($t = 1; $t <= $term; $t++) {
        $gradesByTerm[$t] = [];
    }
    $termsPlaceholders = implode(',', array_fill(0, $term, '?'));
    $stmt = $pdo->prepare("SELECT student_id, term, subject_id, transmuted_grade FROM effective_term_grades
        WHERE section_id = ? AND school_year_id = ? AND term IN ($termsPlaceholders)");
    $stmt->execute(array_merge([$sectionId, $schoolYearId], range(1, $term)));
    foreach ($stmt->fetchAll() as $row) {
        $gradesByTerm[(int) $row['term']][(int) $row['student_id']][(int) $row['subject_id']] = $row['transmuted_grade'];
    }

    // Compound children (e.g. Music-Arts, PE-Health) are intentionally excluded from
    // effective_term_grades — they never count toward the average. But they still need to be
    // DISPLAYED, so fetch their own published grades separately, same publish-gate logic as
    // that view's plain-subject branch (including the term_scope/sex_scope/is_active
    // predicates — without them, a sex-split child subject would double-count or leak here
    // exactly like effective_term_grades used to), scoped to just the child subject ids.
    $childSubjectIds = array_values(array_map(fn($s) => (int) $s['subject_id'], array_filter($subjects, fn($s) => $s['is_child'])));
    if ($childSubjectIds) {
        $childPlaceholders = implode(',', array_fill(0, count($childSubjectIds), '?'));
        // UNION ALL of two plain queries rather than "(sst.sex_scope = 'ALL' OR sst.sex_scope
        // = st.sex)" — that shape (a literal-string comparison OR'd with a column comparison
        // in one expression) can throw "Illegal mix of collations" on some MySQL versions even
        // when every column's stored collation genuinely matches (see
        // db/fix_sex_scope_collation.php). The two branches are mutually exclusive by
        // definition (sex_scope can't be both 'ALL' and a specific sex on the same row), so
        // UNION ALL needs no de-duplication.
        $stmt = $pdo->prepare("SELECT tg.student_id, tg.term, tg.subject_id, tg.transmuted_grade
            FROM term_grades tg
            JOIN students st ON st.id = tg.student_id
            JOIN section_subject_teachers sst ON sst.subject_id = tg.subject_id AND sst.school_year_id = tg.school_year_id
            JOIN submission_status ss ON ss.section_subject_teacher_id = sst.id AND ss.term = tg.term
            WHERE ss.status = 'published' AND sst.section_id = ? AND tg.school_year_id = ?
              AND sst.is_active = 1
              AND (sst.term_scope = 0 OR sst.term_scope = tg.term)
              AND sst.sex_scope = 'ALL'
              AND (sst.major_id IS NULL OR sst.major_id = st.major_id)
              AND tg.term IN ($termsPlaceholders) AND tg.subject_id IN ($childPlaceholders)
            UNION ALL
            SELECT tg.student_id, tg.term, tg.subject_id, tg.transmuted_grade
            FROM term_grades tg
            JOIN students st ON st.id = tg.student_id
            JOIN section_subject_teachers sst ON sst.subject_id = tg.subject_id AND sst.school_year_id = tg.school_year_id
            JOIN submission_status ss ON ss.section_subject_teacher_id = sst.id AND ss.term = tg.term
            WHERE ss.status = 'published' AND sst.section_id = ? AND tg.school_year_id = ?
              AND sst.is_active = 1
              AND (sst.term_scope = 0 OR sst.term_scope = tg.term)
              AND sst.sex_scope = st.sex
              AND tg.term IN ($termsPlaceholders) AND tg.subject_id IN ($childPlaceholders)
            UNION ALL
            SELECT tg.student_id, tg.term, tg.subject_id, tg.transmuted_grade
            FROM term_grades tg
            JOIN section_subject_teachers sst ON sst.subject_id = tg.subject_id AND sst.school_year_id = tg.school_year_id
            JOIN submission_status ss ON ss.section_subject_teacher_id = sst.id AND ss.term = tg.term
            JOIN sst_student_claims ssc ON ssc.section_subject_teacher_id = sst.id AND ssc.student_id = tg.student_id
            WHERE ss.status = 'published' AND sst.section_id = ? AND tg.school_year_id = ?
              AND sst.is_active = 1
              AND (sst.term_scope = 0 OR sst.term_scope = tg.term)
              AND sst.sex_scope = 'MIX'
              AND tg.term IN ($termsPlaceholders) AND tg.subject_id IN ($childPlaceholders)");
        $branchParams = array_merge([$sectionId, $schoolYearId], range(1, $term), $childSubjectIds);
        $stmt->execute(array_merge($branchParams, $branchParams, $branchParams));
        foreach ($stmt->fetchAll() as $row) {
            $gradesByTerm[(int) $row['term']][(int) $row['student_id']][(int) $row['subject_id']] = $row['transmuted_grade'];
        }
    }

    $grades = $gradesByTerm[$term]; // back-compat: current-term-only view (export_csv.php)

    // Per-subject final grade — average of Term 1-3 — only computable once Term 3 is being
    // viewed, since that's the earliest point all three terms could exist.
    $finalGrades = [];
    if ($term === 3) {
        foreach ($students as $student) {
            foreach ($subjects as $subject) {
                $vals = [];
                for ($t = 1; $t <= 3; $t++) {
                    $g = $gradesByTerm[$t][$student['id']][$subject['subject_id']] ?? null;
                    if ($g === null) {
                        $vals = null;
                        break;
                    }
                    $vals[] = (float) $g;
                }
                if ($vals) {
                    $finalGrades[$student['id']][$subject['subject_id']] = round(array_sum($vals) / 3, 2);
                }
            }
        }
    }

    $averages = [];
    $stmt = $pdo->prepare('SELECT student_id, average, rank_in_section FROM general_average_view WHERE section_id = ? AND term = ? AND school_year_id = ?');
    $stmt->execute([$sectionId, $term, $schoolYearId]);
    foreach ($stmt->fetchAll() as $row) {
        $averages[$row['student_id']] = $row;
    }

    return [
        'subjects' => $subjects,
        'students' => $students,
        'grades' => $grades,
        'gradesByTerm' => $gradesByTerm,
        'finalGrades' => $finalGrades,
        'averages' => $averages,
    ];
}

/**
 * Resolves which of a subject's (possibly several, per
 * db/migrations/0011_scoped_teacher_assignments.sql) assignments actually covers a given
 * student, by sex — an 'ALL' assignment as fallback, or null if the subject has no real
 * assignments of its own (a compound parent like MAPEH; callers should fall back to that
 * subject entry's own 'status', already correctly aggregated from its children).
 *
 * Needed because a sex-split subject (e.g. one teacher for boys' TLE, another for girls') can
 * be published for one half and still pending for the other — "is this subject published"
 * stopped being a single fact per subject the moment more than one assignment can cover it.
 *
 * A major-scoped assignment (Special Program sections, db/migrations/0019) is always
 * sex_scope='ALL' with major_id set — checked first, ahead of any generic (major_id null)
 * ALL row, so a special section can carry both a major-specific and a leftover generic
 * assignment without the generic one accidentally winning for a student who has a major.
 *
 * @param array{assignments: array<int, array{sst_id:int, sex_scope:string, major_id:?int, status:string}>} $subject
 * @param array{sex: string, major_id?: ?int} $student
 */
function subject_assignment_for_student(array $subject, array $student): ?array
{
    $studentMajorId = $student['major_id'] ?? null;
    if ($studentMajorId !== null) {
        foreach ($subject['assignments'] as $assignment) {
            if (($assignment['major_id'] ?? null) === (int) $studentMajorId) {
                return $assignment;
            }
        }
    }
    foreach ($subject['assignments'] as $assignment) {
        if ($assignment['sex_scope'] === 'MIX') {
            if (in_array((int) $student['id'], $assignment['claimed_student_ids'] ?? [], true)) {
                return $assignment;
            }
            continue;
        }
        if ($assignment['sex_scope'] === $student['sex']) {
            return $assignment;
        }
    }
    foreach ($subject['assignments'] as $assignment) {
        if ($assignment['sex_scope'] === 'ALL' && ($assignment['major_id'] ?? null) === null) {
            return $assignment;
        }
    }
    return null;
}

/**
 * Turns a scope (ALL/M/F/MIX) into the actual list of student IDs it covers — the one place
 * every conflict/availability check below resolves "coverage" through, so ALL/M/F/MIX are
 * handled uniformly instead of via combinatorial category special-casing. For an existing row,
 * pass its $sstId (MIX reads sst_student_claims). For a not-yet-inserted candidate claim, pass
 * $explicitStudentIds instead (only meaningful when $sexScope === 'MIX').
 */
function resolve_covered_student_ids(PDO $pdo, int $sectionId, string $sexScope, ?int $sstId = null, array $explicitStudentIds = [], ?int $majorId = null): array
{
    if ($sexScope === 'MIX') {
        if ($sstId !== null) {
            $stmt = $pdo->prepare('SELECT student_id FROM sst_student_claims WHERE section_subject_teacher_id = ?');
            $stmt->execute([$sstId]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        return $explicitStudentIds;
    }
    $sql = 'SELECT id FROM students WHERE section_id = ? AND is_active = 1';
    $params = [$sectionId];
    if ($sexScope !== 'ALL') {
        $sql .= ' AND sex = ?';
        $params[] = $sexScope;
    }
    if ($majorId !== null) {
        $sql .= ' AND major_id = ?';
        $params[] = $majorId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Checks whether inserting/updating a section_subject_teachers row with the given
 * (term_scope, sex_scope[, explicit student picks for MIX]) would violate the TLE scoping
 * business rule: in any one term, no student may be covered by two active rows for the same
 * (section, subject, school year). A whole-year row (term_scope=0) shares every term, so it
 * conflicts with any row — whole-year or term-specific — that covers one of its students; but a
 * whole-year Mix row for some students and a term-specific row for OTHER students can coexist
 * (e.g. after admin's "Keep one term only" released a Mix teacher's later terms while classmates
 * stay with another teacher all year). Every grade query already reads coverage per term as
 * (term_scope = 0 OR term_scope = t), so this is safe for grades. Resolves both sides to real student-ID
 * sets (via resolve_covered_student_ids()) and rejects on any intersection — this is what
 * correctly generalizes to MIX without combinatorial special-casing, while producing the exact
 * same accept/reject behavior as before for every ALL/M/F-only combination. The DB unique key
 * only rejects exact-duplicate tuples (or, for MIX, exact-duplicate-by-same-teacher — see
 * db/migrations/0015_mix_sex_scope.sql) — it can't catch a term_scope=0 row coexisting with a
 * specific-term row, or two rows whose actual covered students overlap. Returns an error
 * message if there's a conflict, null if clear.
 */
function sst_scope_conflict(PDO $pdo, int $sectionId, int $subjectId, int $schoolYearId, int $termScope, string $sexScope, ?int $excludeId = null, array $explicitStudentIds = [], ?int $majorId = null): ?string
{
    $sql = 'SELECT sst.id, sst.term_scope, sst.sex_scope, sst.major_id, u.full_name AS teacher_name
        FROM section_subject_teachers sst JOIN users u ON u.id = sst.teacher_id
        WHERE sst.section_id = ? AND sst.subject_id = ? AND sst.school_year_id = ? AND sst.is_active = 1';
    $params = [$sectionId, $subjectId, $schoolYearId];
    if ($excludeId !== null) {
        $sql .= ' AND sst.id != ?';
        $params[] = $excludeId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $existing = $stmt->fetchAll();

    // Rows that share at least one term with the new/edited row.
    $sameTermRows = array_values(array_filter($existing, fn($row) => $termScope === 0 || (int) $row['term_scope'] === 0 || (int) $row['term_scope'] === $termScope));
    if ($sameTermRows) {
        $newIds = resolve_covered_student_ids($pdo, $sectionId, $sexScope, null, $explicitStudentIds, $majorId);
        $newSet = array_flip($newIds);
        foreach ($sameTermRows as $row) {
            $rowMajorId = $row['major_id'] !== null ? (int) $row['major_id'] : null;
            $existingIds = resolve_covered_student_ids($pdo, $sectionId, $row['sex_scope'], (int) $row['id'], [], $rowMajorId);
            if (array_intersect_key($newSet, array_flip($existingIds))) {
                // Keep the friendlier, specific wording only when neither side involves MIX or
                // a major (matches the exact messages this function has always returned);
                // fall back to a generic message otherwise, since "which specific students
                // overlap" is more useful there than a category name.
                if ($sexScope !== 'MIX' && $row['sex_scope'] !== 'MIX' && $majorId === null && $rowMajorId === null) {
                    if ($sexScope === 'ALL' || $row['sex_scope'] === 'ALL') {
                        return 'This term already has an assignment for this section/subject that covers all students — deactivate it first.';
                    }
                    return 'This term already has a ' . ($sexScope === 'M' ? 'Male-only' : 'Female-only') . ' assignment for this section/subject.';
                }
                // Names the actual conflicting assignment whenever a major is on either side —
                // the single most common real case is a subject that already has one generic
                // (no-major, all-students) assignment from before Special Program majors
                // existed, now blocking the first major-specific one; a plain "pick a different
                // set" message left the admin no way to find what to deactivate.
                if ($majorId !== null && $rowMajorId === null && $row['sex_scope'] === 'ALL') {
                    return "This subject already has a generic assignment covering every student in this section, taught by {$row['teacher_name']} — deactivate that one first, then add one major-scoped assignment per major.";
                }
                if ($majorId !== null && $rowMajorId !== null) {
                    return "One or more of these students already has a major-scoped assignment for this subject, taught by {$row['teacher_name']} — pick a different major or deactivate that assignment first.";
                }
                return "This term already has an assignment covering one or more of the selected students, taught by {$row['teacher_name']} — pick a different set or deactivate that assignment first.";
            }
        }
    }

    return null;
}

/**
 * Refuses to narrow an existing assignment's coverage (whole-year -> term-specific,
 * all-students -> one sex, or removing a student from a MIX pick) once it already has real
 * grading activity — assessment items or any submission_status past not_started. Narrowing
 * would silently orphan scores/status rows that belong to terms/students the row no longer
 * covers; that's a data-integrity decision for the admin to resolve manually (e.g. deactivate
 * and recreate), not something to patch up. $newStudentIds is only meaningful (and only
 * checked) when both the old and new sex_scope are 'MIX' — pass null otherwise. A changed
 * $newMajorId (switching majors, or adding/removing one) is treated as narrowing too, even
 * though it's a lateral move rather than strictly narrower — it just as surely orphans the
 * old major's roster's scores once real data exists.
 */
function sst_narrowing_blocked(PDO $pdo, array $oldRow, int $newTermScope, string $newSexScope, ?array $newStudentIds = null, ?int $newMajorId = null): ?string
{
    $isNarrowing = ((int) $oldRow['term_scope'] === 0 && $newTermScope !== 0)
        || ($oldRow['sex_scope'] === 'ALL' && $newSexScope !== 'ALL')
        || ((int) ($oldRow['major_id'] ?? 0) !== (int) ($newMajorId ?? 0));

    if (!$isNarrowing && $oldRow['sex_scope'] === 'MIX' && $newSexScope === 'MIX' && $newStudentIds !== null) {
        $existingStmt = $pdo->prepare('SELECT student_id FROM sst_student_claims WHERE section_subject_teacher_id = ?');
        $existingStmt->execute([(int) $oldRow['id']]);
        $existingIds = $existingStmt->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($existingIds, $newStudentIds)) {
            $isNarrowing = true; // someone already-picked is being removed from the list
        }
    }
    if (!$isNarrowing) {
        return null;
    }

    $sstId = (int) $oldRow['id'];
    $itemsStmt = $pdo->prepare('SELECT COUNT(*) FROM assessment_items WHERE section_subject_teacher_id = ?');
    $itemsStmt->execute([$sstId]);
    if ((int) $itemsStmt->fetchColumn() > 0) {
        return 'This assignment already has assessment items — narrowing its Term or Applies To scope is refused. Deactivate it and create a new assignment instead.';
    }

    $statusStmt = $pdo->prepare("SELECT COUNT(*) FROM submission_status WHERE section_subject_teacher_id = ? AND status <> 'not_started'");
    $statusStmt->execute([$sstId]);
    if ((int) $statusStmt->fetchColumn() > 0) {
        return 'This assignment already has submitted grading activity — narrowing its Term or Applies To scope is refused. Deactivate it and create a new assignment instead.';
    }

    return null;
}

/**
 * Per-bucket (whole-year, or one specific term) availability for a (section, subject, school
 * year) — who's already covered by an active row in that bucket, and by whom, resolved down to
 * individual students. Built once and reused for both the quick All/Male/Female buttons and the
 * Mix student-picker (greying out already-covered checkboxes), since a MIX row already needs
 * per-student resolution and the old flat ALL/M/F-only bucket model can't represent "an M row
 * exists, plus a MIX row already grabbed 3 girls" any other way.
 *
 * @param array<int,array{id:int,term_scope:int,sex_scope:string,teacher_name:string}> $rowsForBucket
 * @param array<int,array{id:int,sex:string,full_name:string}> $roster
 * @return array{covered_by: array<int,string>, uncovered_ids: array<int,int>, quick_open: array<int,string>, mix_available: bool}
 */
function term_bucket_availability(PDO $pdo, int $sectionId, array $rowsForBucket, array $roster): array
{
    $coveredBy = [];
    foreach ($rowsForBucket as $row) {
        $rowMajorId = ($row['major_id'] ?? null) !== null ? (int) $row['major_id'] : null;
        foreach (resolve_covered_student_ids($pdo, $sectionId, $row['sex_scope'], (int) $row['id'], [], $rowMajorId) as $sid) {
            $coveredBy[$sid] = $row['teacher_name'];
        }
    }

    $allIds = array_column($roster, 'id');
    $maleIds = array_column(array_filter($roster, fn($s) => $s['sex'] === 'M'), 'id');
    $femaleIds = array_column(array_filter($roster, fn($s) => $s['sex'] === 'F'), 'id');
    $coveredIds = array_keys($coveredBy);

    $quickOpen = [];
    if (!array_intersect($allIds, $coveredIds)) {
        $quickOpen[] = 'ALL';
    }
    if (!array_intersect($maleIds, $coveredIds)) {
        $quickOpen[] = 'M';
    }
    if (!array_intersect($femaleIds, $coveredIds)) {
        $quickOpen[] = 'F';
    }

    $uncoveredIds = array_values(array_diff($allIds, $coveredIds));

    return [
        'covered_by' => $coveredBy,
        'uncovered_ids' => $uncoveredIds,
        'quick_open' => $quickOpen,
        'mix_available' => (bool) $uncoveredIds,
    ];
}

/**
 * Read-only display helper for the self-claim UI (teacher/claim.php) and admin/assignments.php's
 * Mix picker: reports which parts of a (section, subject, school year) are still open to claim
 * vs. already taken, per term-mode bucket. This is NEVER the write-time authority —
 * sst_scope_conflict() re-validates at submit time regardless of what this returns, since a
 * slot shown open here can be claimed by someone else microseconds later.
 *
 * Returns ['mode' => 'whole_year'|'per_term'|'fresh', 'whole_year' => bucket|null,
 *          'terms' => [1 => bucket, 2 => bucket, 3 => bucket]] where each bucket is
 * term_bucket_availability()'s return shape. 'fresh' means nothing at all has been claimed yet
 * — both a whole-year claim and per-term claims are still genuinely open choices. 'whole_year'
 * means only whole-year rows exist, so the remaining students are offered whole-year too.
 * 'per_term' means at least one term-specific row exists (possibly alongside whole-year rows,
 * e.g. after admin's "Keep one term only"); each term's bucket counts whole-year rows too.
 */
function claim_availability(PDO $pdo, int $sectionId, int $subjectId, int $schoolYearId): array
{
    $stmt = $pdo->prepare('SELECT sst.id, sst.term_scope, sst.sex_scope, sst.major_id, u.full_name AS teacher_name
        FROM section_subject_teachers sst
        JOIN users u ON u.id = sst.teacher_id
        WHERE sst.section_id = ? AND sst.subject_id = ? AND sst.school_year_id = ? AND sst.is_active = 1');
    $stmt->execute([$sectionId, $subjectId, $schoolYearId]);
    $rows = $stmt->fetchAll();

    $rosterStmt = $pdo->prepare("SELECT id, sex, full_name FROM students WHERE section_id = ? AND is_active = 1 ORDER BY FIELD(sex, 'M', 'F'), full_name");
    $rosterStmt->execute([$sectionId]);
    $roster = $rosterStmt->fetchAll();

    $wholeYearRows = array_values(array_filter($rows, fn($r) => (int) $r['term_scope'] === 0));
    $termRows = array_values(array_filter($rows, fn($r) => (int) $r['term_scope'] !== 0));
    if ($wholeYearRows && !$termRows) {
        return ['mode' => 'whole_year', 'whole_year' => term_bucket_availability($pdo, $sectionId, $wholeYearRows, $roster), 'terms' => []];
    }
    if (!$rows) {
        $empty = term_bucket_availability($pdo, $sectionId, [], $roster);
        return ['mode' => 'fresh', 'whole_year' => $empty, 'terms' => [1 => $empty, 2 => $empty, 3 => $empty]];
    }

    $terms = [];
    for ($t = 1; $t <= 3; $t++) {
        // A whole-year row covers its students in every term, so it counts in each term's bucket.
        $terms[$t] = term_bucket_availability($pdo, $sectionId, array_values(array_filter($rows, fn($r) => (int) $r['term_scope'] === 0 || (int) $r['term_scope'] === $t)), $roster);
    }
    return ['mode' => 'per_term', 'whole_year' => null, 'terms' => $terms];
}

/**
 * Renders the Male-then-Female-grouped checkbox list shared by teacher/claim.php's Mix modals
 * and admin/assignments.php's inline Mix picker — the only actual reusable unit between those
 * two UIs (admin's isn't a modal, since its form is free-choice at submit time; see the plan).
 * Already-covered students render disabled with "Taken by {name}"; $checkedIds pre-checks
 * (used when editing an existing Mix row). $formPrefix namespaces the input name so multiple
 * pickers can coexist on one page (e.g. one per term) without colliding.
 *
 * @param array<int,array{id:int,sex:string,full_name:string}> $roster
 * @param array<int,string> $coveredBy student_id => teacher_name
 * @param array<int,int> $checkedIds
 */
function render_student_picker(array $roster, array $coveredBy, array $checkedIds, string $formPrefix): string
{
    $checkedSet = array_flip($checkedIds);
    $lastSex = null;
    $html = '';
    foreach ($roster as $student) {
        if ($student['sex'] !== $lastSex) {
            $lastSex = $student['sex'];
            $label = $student['sex'] === 'M' ? 'Male' : 'Female';
            $html .= '<div class="text-xs font-semibold text-slate-500 uppercase tracking-wide mt-3 mb-1">' . h($label) . '</div>';
        }
        $sid = (int) $student['id'];
        $taken = $coveredBy[$sid] ?? null;
        $checked = isset($checkedSet[$sid]) ? ' checked' : '';
        $disabled = $taken !== null ? ' disabled' : '';
        $html .= '<label class="flex items-center gap-2 px-2 py-1.5 rounded-lg text-sm ' . ($taken !== null ? 'text-slate-400' : 'hover:bg-slate-50') . '">'
            . '<input type="checkbox" name="' . h($formPrefix) . '[]" value="' . $sid . '"' . $checked . $disabled . '>'
            . '<span>' . h($student['full_name']) . '</span>'
            . ($taken !== null ? '<span class="text-xs text-slate-400 ml-auto">Taken by ' . h($taken) . '</span>' : '')
            . '</label>';
    }
    return $html;
}

/**
 * Sections a teacher can browse to self-claim, resolved from their active claim_eligibility
 * rows (subject + grade level) joined to that grade level's active sections for the school
 * year, each annotated with claim_availability(). Returned grouped by (subject, grade level)
 * — one group per eligibility row, since a teacher can hold several (e.g. TLE Grade 10 +
 * TLE Grade 7 + Araling Panlipunan Grade 8 all at once).
 */
function get_claimable_sections(int $teacherId, int $schoolYearId): array
{
    $pdo = db();
    $eligStmt = $pdo->prepare('SELECT ce.subject_id, ce.grade_level_id, sub.subject_name, gl.name AS grade_level, gl.sort_order
        FROM claim_eligibility ce
        JOIN subjects sub ON sub.id = ce.subject_id
        JOIN grade_levels gl ON gl.id = ce.grade_level_id
        WHERE ce.teacher_id = ? AND ce.school_year_id = ? AND ce.is_active = 1
        ORDER BY gl.sort_order, sub.subject_name');
    $eligStmt->execute([$teacherId, $schoolYearId]);
    $eligibility = $eligStmt->fetchAll();

    $sectionStmt = $pdo->prepare('SELECT id, section_name FROM sections WHERE grade_level_id = ? AND school_year_id = ? AND is_active = 1 ORDER BY section_name');

    $groups = [];
    foreach ($eligibility as $elig) {
        $sectionStmt->execute([$elig['grade_level_id'], $schoolYearId]);
        $sectionRows = [];
        foreach ($sectionStmt->fetchAll() as $sec) {
            $sectionRows[] = [
                'section_id' => (int) $sec['id'],
                'section_name' => $sec['section_name'],
                'availability' => claim_availability($pdo, (int) $sec['id'], (int) $elig['subject_id'], $schoolYearId),
            ];
        }
        $groups[] = [
            'subject_id' => (int) $elig['subject_id'],
            'subject_name' => $elig['subject_name'],
            'grade_level' => $elig['grade_level'],
            'sections' => $sectionRows,
        ];
    }

    return $groups;
}

/**
 * Turns a full name into a username for admin/import_teachers.php: last word = surname,
 * everything before it (minus single-letter initials like "V.") = given names, concatenated
 * + lowercased, joined to the lowercased surname with "_". Falls back to just the first
 * given-name word if the combined candidate would exceed 20 characters.
 *
 * Known, deliberate simplification: a multi-word surname particle ("Dela Cruz", "De Guzman",
 * "Del Rosario") gets partially absorbed into the given-name blob, since only the literal
 * last word is treated as the surname. Still produces a unique, working username — just not
 * a perfectly "correct"-looking surname split. Not worth a fuzzy particle whitelist here.
 */
function generate_username(string $fullName): string
{
    $words = preg_split('/\s+/u', trim($fullName));
    $words = array_values(array_filter($words, fn($w) => $w !== ''));
    if (!$words) {
        return 'teacher';
    }

    // Drop trailing generational suffixes (Jr., Sr., II-V) before picking the surname —
    // otherwise "Pedro Santos Jr." would surname-ify as "jr".
    $suffixes = ['jr', 'jr.', 'sr', 'sr.', 'ii', 'iii', 'iv', 'v'];
    while (count($words) > 1 && in_array(mb_strtolower(rtrim(end($words), '.')), $suffixes, true)) {
        array_pop($words);
    }

    $clean = fn($w) => mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $w));

    if (count($words) === 1) {
        return $clean($words[0]) ?: 'teacher';
    }

    $surname = $clean(array_pop($words));
    // Drop single-letter "initial" tokens (e.g. "V." -> "v", length 1 after cleaning).
    $givenWords = array_values(array_filter($words, fn($w) => mb_strlen($clean($w)) > 1));
    if (!$givenWords) {
        // Everything before the surname was initials only (e.g. "J. Reyes") — surname alone,
        // no leading underscore.
        return $surname !== '' ? $surname : 'teacher';
    }

    $allGiven = implode('', array_map($clean, $givenWords));
    $candidate = $allGiven . '_' . $surname;
    if (mb_strlen($candidate) > 20) {
        $candidate = $clean($givenWords[0]) . '_' . $surname;
    }
    return $candidate;
}

/** Appends 2, 3, 4... until unique against both the DB and the rest of this import batch. */
function resolve_unique_username(PDO $pdo, string $base, array &$usedInBatch): string
{
    $existsStmt = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
    $candidate = $base;
    $n = 2;
    while (true) {
        if (!isset($usedInBatch[$candidate])) {
            $existsStmt->execute([$candidate]);
            if (!$existsStmt->fetchColumn()) {
                break;
            }
        }
        $candidate = $base . $n;
        $n++;
    }
    $usedInBatch[$candidate] = true;
    return $candidate;
}


/**
 * Admin-only fix for a whole-year assignment that should have covered one term (e.g. a Mix
 * claim made for "All Terms" by mistake): narrows it to $keepTerm and releases the other two
 * terms so their students become unclaimed again for whoever really teaches them.
 *
 * The kept term is left exactly as it is (items, scores, status, published grades). For each
 * released term this deletes the assignment's own assessment items and scores, the computed
 * term grades and failing-grade reasons of the students it covered, and resets the term's
 * submission status. Refused if a released term is submitted, published, or has ever had a
 * grade edit request (i.e. was published at some point) — those need the Head Teacher first.
 *
 * With $apply = false it only reports what would happen (the admin's preview).
 *
 * @return array{ok: bool, error: ?string, terms: array<int, array{status: string, items: int, scores: int}>, keep_empty: bool}
 */
function sst_keep_single_term(PDO $pdo, int $sstId, int $keepTerm, bool $apply): array
{
    $result = ['ok' => false, 'error' => null, 'terms' => [], 'keep_empty' => false];
    $rowStmt = $pdo->prepare('SELECT * FROM section_subject_teachers WHERE id = ?');
    $rowStmt->execute([$sstId]);
    $row = $rowStmt->fetch();
    if (!$row || (int) $row['is_active'] !== 1) {
        $result['error'] = 'Assignment not found or not active.';
        return $result;
    }
    if ((int) $row['term_scope'] !== 0) {
        $result['error'] = 'This assignment already covers a single term.';
        return $result;
    }
    if ($keepTerm < 1 || $keepTerm > 3) {
        $result['error'] = 'Pick the term to keep.';
        return $result;
    }

    $statusStmt = $pdo->prepare('SELECT status FROM submission_status WHERE section_subject_teacher_id = ? AND term = ?');
    $countItems = $pdo->prepare('SELECT COUNT(*) FROM assessment_items WHERE section_subject_teacher_id = ? AND term = ?');
    $countScores = $pdo->prepare('SELECT COUNT(*) FROM student_scores ss JOIN assessment_items ai ON ai.id = ss.assessment_item_id
        WHERE ai.section_subject_teacher_id = ? AND ai.term = ? AND ss.raw_score IS NOT NULL');
    $countRequests = $pdo->prepare('SELECT COUNT(*) FROM grade_edit_requests WHERE section_subject_teacher_id = ? AND term = ?');
    $blocked = [];
    for ($t = 1; $t <= 3; $t++) {
        $statusStmt->execute([$sstId, $t]);
        $status = (string) ($statusStmt->fetchColumn() ?: 'not_started');
        $countItems->execute([$sstId, $t]);
        $countScores->execute([$sstId, $t]);
        $result['terms'][$t] = ['status' => $status, 'items' => (int) $countItems->fetchColumn(), 'scores' => (int) $countScores->fetchColumn()];
        if ($t === $keepTerm) {
            continue;
        }
        $countRequests->execute([$sstId, $t]);
        if (in_array($status, ['submitted_for_review', 'published'], true) || (int) $countRequests->fetchColumn() > 0) {
            $blocked[] = "Term $t (" . (STATUS_LABELS[$status] ?? $status) . ')';
        }
    }
    $result['keep_empty'] = $result['terms'][$keepTerm]['scores'] === 0 && $result['terms'][$keepTerm]['status'] === 'not_started';
    if ($blocked) {
        $result['error'] = 'Can\'t release ' . implode(' and ', $blocked) . ' — it has been submitted or published. The Head Teacher must return it first (or, if published, it has to stay).';
        return $result;
    }

    $majorId = $row['major_id'] !== null ? (int) $row['major_id'] : null;
    $explicitIds = $row['sex_scope'] === 'MIX'
        ? array_map('intval', $pdo->query('SELECT student_id FROM sst_student_claims WHERE section_subject_teacher_id = ' . $sstId)->fetchAll(PDO::FETCH_COLUMN))
        : [];
    $conflict = sst_scope_conflict($pdo, (int) $row['section_id'], (int) $row['subject_id'], (int) $row['school_year_id'], $keepTerm, $row['sex_scope'], $sstId, $explicitIds, $majorId);
    if ($conflict) {
        $result['error'] = $conflict;
        return $result;
    }
    if (!$apply) {
        $result['ok'] = true;
        return $result;
    }

    $released = array_values(array_diff([1, 2, 3], [$keepTerm]));
    $covered = resolve_covered_student_ids($pdo, (int) $row['section_id'], $row['sex_scope'], $sstId, [], $majorId);
    $inTerms = implode(',', $released);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE ss FROM student_scores ss JOIN assessment_items ai ON ai.id = ss.assessment_item_id
            WHERE ai.section_subject_teacher_id = ? AND ai.term IN ($inTerms)")->execute([$sstId]);
        $pdo->prepare("DELETE FROM assessment_items WHERE section_subject_teacher_id = ? AND term IN ($inTerms)")->execute([$sstId]);
        if ($covered) {
            // Safe to delete outright: no other active row could have covered these students
            // in these terms (a whole-year row can't overlap anyone), so these grades came
            // from this assignment alone.
            $ph = implode(',', array_fill(0, count($covered), '?'));
            $args = array_merge([(int) $row['subject_id'], (int) $row['school_year_id']], $covered);
            $pdo->prepare("DELETE FROM term_grades WHERE subject_id = ? AND school_year_id = ? AND term IN ($inTerms) AND student_id IN ($ph)")->execute($args);
            $pdo->prepare("DELETE FROM term_grade_fail_reasons WHERE subject_id = ? AND school_year_id = ? AND term IN ($inTerms) AND student_id IN ($ph)")->execute($args);
        }
        $pdo->prepare("UPDATE submission_status SET status = 'not_started', submitted_at = NULL, reviewed_by = NULL, reviewed_at = NULL, revision_comment = NULL
            WHERE section_subject_teacher_id = ? AND term IN ($inTerms)")->execute([$sstId]);
        $pdo->prepare('UPDATE section_subject_teachers SET term_scope = ? WHERE id = ?')->execute([$keepTerm, $sstId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        $result['error'] = 'Nothing was changed — the update failed: ' . $e->getMessage();
        return $result;
    }

    // A component of a combined subject (e.g. MAPEH's Music-Arts): refresh the merged parent
    // grade for the released terms so it doesn't keep a value built from the deleted one.
    $parentStmt = $pdo->prepare('SELECT parent_subject_id FROM subjects WHERE id = ?');
    $parentStmt->execute([(int) $row['subject_id']]);
    $parentId = $parentStmt->fetchColumn();
    if ($parentId) {
        require_once __DIR__ . '/gradeCalc.php';
        foreach ($covered as $sid) {
            foreach ($released as $t) {
                recompute_compound_term_grade((int) $sid, (int) $parentId, $t, (int) $row['school_year_id']);
            }
        }
    }
    $result['ok'] = true;
    return $result;
}
