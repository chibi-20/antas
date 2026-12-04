<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/helpers.php';

require_role(['admin']);
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    // Only the actual-assignment actions use section_id/term_scope/sex_scope — the
    // eligibility-tagging actions below have their own, smaller field set.
    if ($action === 'create' || $action === 'update') {
        $schoolYearId = (int) ($_POST['school_year_id'] ?? 0);
        $sectionId = (int) ($_POST['section_id'] ?? 0);
        $subjectId = (int) ($_POST['subject_id'] ?? 0);
        $teacherId = (int) ($_POST['teacher_id'] ?? 0);
        $termScope = (int) ($_POST['term_scope'] ?? 0);
        $sexScope = $_POST['sex_scope'] ?? 'ALL';
        $studentIds = array_values(array_unique(array_map('intval', $_POST['student_ids'] ?? [])));
        $err = (!$schoolYearId || !$sectionId || !$subjectId || !$teacherId) ? 'All fields are required.' : null;
        if (!$err && ($termScope < 0 || $termScope > 3)) {
            $err = 'Invalid term.';
        }
        if (!$err && !in_array($sexScope, ['ALL', 'M', 'F', 'MIX'], true)) {
            $err = 'Invalid "Applies To" value.';
        }
        if (!$err && $sexScope === 'MIX') {
            if (!$studentIds) {
                $err = 'Pick at least one student — use "Or create a Mix assignment" below, which shows the student picker.';
            } else {
                // A disabled checkbox is omitted by a real browser, but a crafted request
                // isn't — every posted id must genuinely belong to this section and be active.
                $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
                $validStmt = $pdo->prepare("SELECT id FROM students WHERE section_id = ? AND is_active = 1 AND id IN ($placeholders)");
                $validStmt->execute(array_merge([$sectionId], $studentIds));
                if (count($validStmt->fetchAll(PDO::FETCH_COLUMN)) !== count($studentIds)) {
                    $err = 'One or more selected students are no longer valid — please try again.';
                }
            }
        }

        // A major-scoped assignment (Special Program sections, db/migrations/0019) restricts
        // this subject to students of one major — mutually exclusive with M/F/MIX, so picking
        // a major always forces sex_scope back to ALL server-side too (the form's own JS
        // already does this, this is just defense in depth against a crafted request).
        $majorId = (int) ($_POST['major_id'] ?? 0) ?: null;
        if (!$err && $majorId !== null) {
            $sexScope = 'ALL';
            $sectionCheck = $pdo->prepare('SELECT is_special_program FROM sections WHERE id = ?');
            $sectionCheck->execute([$sectionId]);
            if (!$sectionCheck->fetchColumn()) {
                $err = 'A major can only be set for a Special Program section — tag the section first on the Sections page.';
            } else {
                $majorCheck = $pdo->prepare('SELECT is_active FROM majors WHERE id = ?');
                $majorCheck->execute([$majorId]);
                $majorActive = $majorCheck->fetchColumn();
                if ($majorActive === false || !$majorActive) {
                    $err = 'Invalid or inactive major.';
                } else {
                    // Compound subjects (e.g. MAPEH's Music-Arts/PE-Health) are never
                    // major-scoped — effective_term_grades' compound-parent branch has no
                    // major awareness, so one major's unpublished status would incorrectly
                    // gate every other major's merged average.
                    $subjectCheck = $pdo->prepare('SELECT parent_subject_id FROM subjects WHERE id = ?');
                    $subjectCheck->execute([$subjectId]);
                    $parentSubjectId = $subjectCheck->fetchColumn();
                    if ($parentSubjectId !== false && $parentSubjectId !== null) {
                        $err = 'A major cannot be set on a compound subject component (e.g. a MAPEH component) — pick a different subject.';
                    }
                }
            }
        }
    }

    if ($action === 'create') {
        if (!$err) {
            $err = sst_scope_conflict($pdo, $sectionId, $subjectId, $schoolYearId, $termScope, $sexScope, null, $studentIds, $majorId);
        }
        if ($err) {
            flash_set('error', $err);
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("INSERT INTO section_subject_teachers (section_id, subject_id, teacher_id, created_via, school_year_id, term_scope, sex_scope, major_id) VALUES (?, ?, ?, 'admin', ?, ?, ?, ?)")
                    ->execute([$sectionId, $subjectId, $teacherId, $schoolYearId, $termScope, $sexScope, $majorId]);
                $sstId = (int) $pdo->lastInsertId();
                if ($sexScope === 'MIX') {
                    $claimStmt = $pdo->prepare('INSERT INTO sst_student_claims (section_subject_teacher_id, student_id) VALUES (?, ?)');
                    foreach ($studentIds as $sid) {
                        $claimStmt->execute([$sstId, $sid]);
                    }
                }
                $stmt = $pdo->prepare('INSERT INTO submission_status (section_subject_teacher_id, term, status) VALUES (?, ?, ?)');
                for ($t = 1; $t <= 3; $t++) {
                    $stmt->execute([$sstId, $t, 'not_started']);
                }
                $pdo->commit();
                flash_set('success', 'Assignment created — submission tracking initialized for all 3 terms.');
            } catch (PDOException $e) {
                $pdo->rollBack();
                flash_set('error', 'Could not create assignment — this section/subject/school year combination may already exist.');
            }
        }
    } elseif ($action === 'update') {
        $id = (int) $_POST['id'];
        if (!$err) {
            $s = $pdo->prepare('SELECT * FROM section_subject_teachers WHERE id = ?');
            $s->execute([$id]);
            $oldRow = $s->fetch();
            if (!$oldRow) {
                $err = 'Assignment not found.';
            } else {
                $newStudentIds = ($oldRow['sex_scope'] === 'MIX' && $sexScope === 'MIX') ? $studentIds : null;
                $err = sst_narrowing_blocked($pdo, $oldRow, $termScope, $sexScope, $newStudentIds, $majorId)
                    ?? sst_scope_conflict($pdo, $sectionId, $subjectId, $schoolYearId, $termScope, $sexScope, $id, $studentIds, $majorId);
            }
        }
        if ($err) {
            flash_set('error', $err);
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE section_subject_teachers SET section_id=?, subject_id=?, teacher_id=?, school_year_id=?, term_scope=?, sex_scope=?, major_id=? WHERE id=?')
                    ->execute([$sectionId, $subjectId, $teacherId, $schoolYearId, $termScope, $sexScope, $majorId, $id]);
                // Full replace is simplest and correct at these list sizes — delete then
                // re-insert rather than diffing, mirroring how the rest of this codebase
                // prefers a plain rewrite over incremental patching when the data is small.
                $pdo->prepare('DELETE FROM sst_student_claims WHERE section_subject_teacher_id = ?')->execute([$id]);
                if ($sexScope === 'MIX') {
                    $claimStmt = $pdo->prepare('INSERT INTO sst_student_claims (section_subject_teacher_id, student_id) VALUES (?, ?)');
                    foreach ($studentIds as $sid) {
                        $claimStmt->execute([$id, $sid]);
                    }
                }
                $pdo->commit();
                flash_set('success', 'Assignment updated.');
            } catch (PDOException $e) {
                $pdo->rollBack();
                flash_set('error', 'Could not update assignment — this section/subject/school year/term/scope combination may already exist.');
            }
        }
    } elseif ($action === 'toggle_active') {
        $id = (int) $_POST['id'];
        try {
            // retired_dedup_id must move with is_active (0 while active, this row's own id
            // once retired) so the unique key never lets a deactivated row block reuse of its
            // slot, nor two simultaneously-active rows share one — see
            // db/migrations/0016_fix_deactivated_slot_reuse.sql. "is_active" on the right of
            // retired_dedup_id's CASE refers to the NEW (just-flipped) value, per MySQL's
            // left-to-right multi-column UPDATE evaluation.
            $pdo->prepare('UPDATE section_subject_teachers SET is_active = NOT is_active, retired_dedup_id = CASE WHEN is_active THEN 0 ELSE id END WHERE id = ?')->execute([$id]);
            flash_set('success', 'Status updated.');
        } catch (PDOException $e) {
            // Reactivating this row would collide with another assignment that already
            // actively covers the exact same section/subject/year/term/scope.
            flash_set('error', 'Could not reactivate — another active assignment already covers this exact section/subject/term/scope. Deactivate that one first.');
        }
    } elseif ($action === 'eligibility_create') {
        $teacherId = (int) ($_POST['teacher_id'] ?? 0);
        $subjectId = (int) ($_POST['subject_id'] ?? 0);
        $gradeLevelId = (int) ($_POST['grade_level_id'] ?? 0);
        $schoolYearId = (int) ($_POST['school_year_id'] ?? 0);
        $err = (!$teacherId || !$subjectId || !$gradeLevelId || !$schoolYearId) ? 'All fields are required.' : null;
        if ($err) {
            flash_set('error', $err);
        } else {
            try {
                $pdo->prepare('INSERT INTO claim_eligibility (teacher_id, subject_id, grade_level_id, school_year_id) VALUES (?, ?, ?, ?)')
                    ->execute([$teacherId, $subjectId, $gradeLevelId, $schoolYearId]);
                flash_set('success', 'Teacher tagged as eligible to self-claim — they can now pick their own sections from their dashboard.');
            } catch (PDOException $e) {
                flash_set('error', 'Could not save — this teacher/subject/grade level/school year combination may already exist.');
            }
        }
    } elseif ($action === 'eligibility_toggle_active') {
        $id = (int) $_POST['id'];
        $pdo->prepare('UPDATE claim_eligibility SET is_active = NOT is_active WHERE id = ?')->execute([$id]);
        flash_set('success', 'Status updated.');
    } elseif ($action === 'keep_term') {
        // "Keep one term only" — see sst_keep_single_term(). Requires the typed confirmation
        // so a stray click can never wipe a term's class record.
        $id = (int) ($_POST['id'] ?? 0);
        $keep = (int) ($_POST['keep'] ?? 0);
        if (strtoupper(trim((string) ($_POST['confirm_word'] ?? ''))) !== 'RELEASE') {
            flash_set('error', 'Type RELEASE in the box to confirm.');
            redirect('/admin/assignments.php?keep_term=' . $id . '&keep=' . $keep);
        }
        $res = sst_keep_single_term($pdo, $id, $keep, true);
        if (!$res['ok']) {
            flash_set('error', $res['error']);
            redirect('/admin/assignments.php?keep_term=' . $id . '&keep=' . $keep);
        }
        $released = implode(' and ', array_map(fn($t) => "Term $t", array_diff([1, 2, 3], [$keep])));
        flash_set('success', "Done — this assignment now covers Term $keep only. Its students are unclaimed for $released, so the right teacher can now claim them.");
        $tid = (int) $pdo->query('SELECT teacher_id FROM section_subject_teachers WHERE id = ' . $id)->fetchColumn();
        redirect('/admin/assignments.php?teacher_id=' . $tid);
    }
    redirect('/admin/assignments.php');
}

$schoolYears = $pdo->query('SELECT * FROM school_years ORDER BY year_label DESC')->fetchAll();
$sections = $pdo->query('SELECT sec.*, gl.name AS grade_level, gl.sort_order, sy.year_label FROM sections sec
    JOIN grade_levels gl ON gl.id = sec.grade_level_id
    JOIN school_years sy ON sy.id = sec.school_year_id
    ORDER BY sy.year_label DESC, gl.sort_order, sec.section_name')->fetchAll();
// Compound parent subjects (e.g. MAPEH) are never directly assigned to a teacher — only
// their components (e.g. Music-Arts, PE-Health) are. See admin/subjects.php.
$subjects = $pdo->query("SELECT * FROM subjects WHERE is_active = 1
    AND id NOT IN (SELECT DISTINCT parent_subject_id FROM subjects WHERE parent_subject_id IS NOT NULL)
    ORDER BY subject_name")->fetchAll();
$teachers = $pdo->query("SELECT * FROM users WHERE role = 'subject_teacher' AND is_active = 1 ORDER BY full_name")->fetchAll();
$gradeLevels = $pdo->query('SELECT * FROM grade_levels WHERE is_active = 1 ORDER BY sort_order')->fetchAll();
$sectionLabels = array_map(fn($s) => ['id' => $s['id'], 'label' => $s['grade_level'] . ' - ' . $s['section_name'] . ' (' . $s['year_label'] . ')', 'is_special_program' => (int) $s['is_special_program']], $sections);
$majors = $pdo->query('SELECT * FROM majors WHERE is_active = 1 ORDER BY major_name')->fetchAll();

$assignments = $pdo->query('SELECT sst.*, gl.name AS grade_level, sec.section_name, sub.subject_name, u.full_name AS teacher_name, sy.year_label, maj.major_name,
        (SELECT COUNT(*) FROM sst_student_claims ssc WHERE ssc.section_subject_teacher_id = sst.id) AS mix_claim_count
    FROM section_subject_teachers sst
    JOIN sections sec ON sec.id = sst.section_id
    JOIN grade_levels gl ON gl.id = sec.grade_level_id
    JOIN subjects sub ON sub.id = sst.subject_id
    JOIN users u ON u.id = sst.teacher_id
    JOIN school_years sy ON sy.id = sst.school_year_id
    LEFT JOIN majors maj ON maj.id = sst.major_id
    ORDER BY sy.year_label DESC, gl.sort_order, sec.section_name, sub.subject_name')->fetchAll();

$eligibility = $pdo->query('SELECT ce.*, u.full_name AS teacher_name, sub.subject_name, gl.name AS grade_level, sy.year_label
    FROM claim_eligibility ce
    JOIN users u ON u.id = ce.teacher_id
    JOIN subjects sub ON sub.id = ce.subject_id
    JOIN grade_levels gl ON gl.id = ce.grade_level_id
    JOIN school_years sy ON sy.id = ce.school_year_id
    ORDER BY sy.year_label DESC, u.full_name, gl.sort_order, sub.subject_name')->fetchAll();

$editing = null;
if (isset($_GET['edit'])) {
    $s = $pdo->prepare('SELECT * FROM section_subject_teachers WHERE id = ?');
    $s->execute([(int) $_GET['edit']]);
    $editing = $s->fetch() ?: null;
}

// Editing an existing Mix row shows the picker inline immediately (no round trip needed — the
// section/subject/year are already fixed by $editing). Converting an ALL/M/F row TO Mix via
// this same form isn't supported in this pass — deactivate it and use the dedicated "create a
// Mix assignment" flow below instead, which is a two-step reveal-on-reload since admin's form
// is free-choice and there's no single roster to pre-render before those choices are made.
$editingMixRoster = [];
$editingMixCoveredBy = [];
$editingMixCheckedIds = [];
if ($editing && $editing['sex_scope'] === 'MIX') {
    $rosterStmt = $pdo->prepare("SELECT id, sex, full_name FROM students WHERE section_id = ? AND is_active = 1 ORDER BY FIELD(sex, 'M', 'F'), full_name");
    $rosterStmt->execute([$editing['section_id']]);
    $editingMixRoster = $rosterStmt->fetchAll();
    $siblingRowsStmt = $pdo->prepare('SELECT sst.id, sst.term_scope, sst.sex_scope, sst.teacher_id, u.full_name AS teacher_name
        FROM section_subject_teachers sst JOIN users u ON u.id = sst.teacher_id
        WHERE sst.section_id = ? AND sst.subject_id = ? AND sst.school_year_id = ? AND sst.is_active = 1 AND sst.id != ?
          AND (? = 0 OR sst.term_scope = 0 OR sst.term_scope = ?)');
    $siblingRowsStmt->execute([$editing['section_id'], $editing['subject_id'], $editing['school_year_id'], $editing['id'], $editing['term_scope'], $editing['term_scope']]);
    $bucket = term_bucket_availability($pdo, (int) $editing['section_id'], $siblingRowsStmt->fetchAll(), $editingMixRoster);
    $editingMixCoveredBy = $bucket['covered_by'];
    $claimsStmt = $pdo->prepare('SELECT student_id FROM sst_student_claims WHERE section_subject_teacher_id = ?');
    $claimsStmt->execute([$editing['id']]);
    $editingMixCheckedIds = $claimsStmt->fetchAll(PDO::FETCH_COLUMN);
}

// "Or create a Mix assignment" flow, step 2: once step 1's small GET form has picked
// School Year/Section/Subject/Teacher/Term, show the real picker + submit form.
$mixPreview = null;
if (!$editing && isset($_GET['pv_section_id'], $_GET['pv_subject_id'], $_GET['pv_school_year_id'], $_GET['pv_teacher_id'])) {
    $pvSectionId = (int) $_GET['pv_section_id'];
    $pvSubjectId = (int) $_GET['pv_subject_id'];
    $pvSchoolYearId = (int) $_GET['pv_school_year_id'];
    $pvTeacherId = (int) $_GET['pv_teacher_id'];
    $pvTermScope = (int) ($_GET['pv_term_scope'] ?? 0);
    if ($pvSectionId && $pvSubjectId && $pvSchoolYearId && $pvTeacherId) {
        $rosterStmt = $pdo->prepare("SELECT id, sex, full_name FROM students WHERE section_id = ? AND is_active = 1 ORDER BY FIELD(sex, 'M', 'F'), full_name");
        $rosterStmt->execute([$pvSectionId]);
        $pvRoster = $rosterStmt->fetchAll();
        $pvRowsStmt = $pdo->prepare('SELECT id, term_scope, sex_scope, teacher_id, (SELECT full_name FROM users WHERE id = teacher_id) AS teacher_name
            FROM section_subject_teachers WHERE section_id = ? AND subject_id = ? AND school_year_id = ? AND is_active = 1
              AND (? = 0 OR term_scope = 0 OR term_scope = ?)');
        // Any row sharing a term with the new one (a whole-year row shares every term).
        $pvRowsStmt->execute([$pvSectionId, $pvSubjectId, $pvSchoolYearId, $pvTermScope, $pvTermScope]);
        $mixPreview = [
            'section_id' => $pvSectionId, 'subject_id' => $pvSubjectId, 'school_year_id' => $pvSchoolYearId,
            'teacher_id' => $pvTeacherId, 'term_scope' => $pvTermScope,
            'bucket' => term_bucket_availability($pdo, $pvSectionId, $pvRowsStmt->fetchAll(), $pvRoster),
            'roster' => $pvRoster,
        ];
    }
}

// Card view: one card per teacher (avatar, subject/section counts) instead of one long flat
// table — clicking a card drills into just that teacher's assignments, which is where the
// full Year/Section/Subject/Status/actions table (unchanged) actually renders.
$teacherSummaries = [];
foreach ($assignments as $a) {
    $tid = (int) $a['teacher_id'];
    if (!isset($teacherSummaries[$tid])) {
        $teacherSummaries[$tid] = [
            'teacher_id' => $tid,
            'teacher_name' => $a['teacher_name'],
            'total' => 0,
            'active' => 0,
            'subjects' => [],
            'sections' => [],
        ];
    }
    $teacherSummaries[$tid]['total']++;
    if ($a['is_active']) {
        $teacherSummaries[$tid]['active']++;
    }
    $teacherSummaries[$tid]['subjects'][$a['subject_name']] = true;
    $teacherSummaries[$tid]['sections'][$a['grade_level'] . ' - ' . $a['section_name']] = true;
}
// A teacher who's been tagged eligible but hasn't self-claimed anything yet has zero rows
// in $assignments — without this, they'd never get a card and admin could never drill in
// to see/manage their eligibility tags.
foreach ($eligibility as $e) {
    $tid = (int) $e['teacher_id'];
    if (!isset($teacherSummaries[$tid])) {
        $teacherSummaries[$tid] = [
            'teacher_id' => $tid,
            'teacher_name' => $e['teacher_name'],
            'total' => 0,
            'active' => 0,
            'subjects' => [],
            'sections' => [],
        ];
    }
}
usort($teacherSummaries, fn($a, $b) => strcmp($a['teacher_name'], $b['teacher_name']));

// "Keep one term only" preview (admin-only fix for a teacher who claimed All Terms by mistake).
$keepTerm = null;
if (isset($_GET['keep_term'])) {
    $kt = $pdo->prepare('SELECT sst.*, gl.name AS grade_level, sec.section_name, sub.subject_name, u.full_name AS teacher_name, sy.year_label,
            (SELECT COUNT(*) FROM sst_student_claims ssc WHERE ssc.section_subject_teacher_id = sst.id) AS mix_claim_count
        FROM section_subject_teachers sst
        JOIN sections sec ON sec.id = sst.section_id
        JOIN grade_levels gl ON gl.id = sec.grade_level_id
        JOIN subjects sub ON sub.id = sst.subject_id
        JOIN users u ON u.id = sst.teacher_id
        JOIN school_years sy ON sy.id = sst.school_year_id
        WHERE sst.id = ?');
    $kt->execute([(int) $_GET['keep_term']]);
    if ($row = $kt->fetch()) {
        $keep = (int) ($_GET['keep'] ?? 0);
        $keepTerm = ['row' => $row, 'keep' => $keep, 'check' => $keep ? sst_keep_single_term($pdo, (int) $row['id'], $keep, false) : null];
    }
}

$viewTeacherId = (int) ($_GET['teacher_id'] ?? 0);
$viewTeacherAssignments = $viewTeacherId ? array_values(array_filter($assignments, fn($a) => (int) $a['teacher_id'] === $viewTeacherId)) : [];
$viewTeacherEligibility = $viewTeacherId ? array_values(array_filter($eligibility, fn($e) => (int) $e['teacher_id'] === $viewTeacherId)) : [];
$viewTeacherName = null;
if ($viewTeacherId) {
    // Not sourced from $viewTeacherAssignments[0] — that's undefined for an eligibility-only
    // teacher with zero assignments, and $teacherSummaries' keys aren't reliable here since
    // usort() above reindexed them.
    $tn = $pdo->prepare('SELECT full_name FROM users WHERE id = ?');
    $tn->execute([$viewTeacherId]);
    $viewTeacherName = $tn->fetchColumn() ?: null;
}

render_header('Subject Assignments');
?>
<?php if ($keepTerm): $kr = $keepTerm['row']; $kc = $keepTerm['check']; ?>
<div id="keep-term" class="bg-white dark:bg-slate-800 border-2 border-amber-300 dark:border-amber-600 rounded-xl shadow-sm p-6 mb-6 max-w-2xl">
  <h2 class="font-semibold text-lg mb-1">Keep one term only</h2>
  <p class="text-sm text-slate-600 dark:text-slate-300 mb-4">
    <strong><?= h($kr['teacher_name']) ?></strong> — <?= h($kr['subject_name']) ?>, <?= h($kr['grade_level'] . ' - ' . $kr['section_name']) ?> (<?= h($kr['year_label']) ?>),
    <?= $kr['sex_scope'] === 'MIX' ? 'Mix (' . (int) $kr['mix_claim_count'] . ' students)' : h(['ALL' => 'All Students', 'M' => 'Male Only', 'F' => 'Female Only'][$kr['sex_scope']] ?? $kr['sex_scope']) ?>.
    Use this when the teacher picked <em>All Terms</em> but really teaches only one term. The term you keep stays exactly as it is; the other two terms are released so their students show as unclaimed.
  </p>
  <?php if ((int) $kr['term_scope'] !== 0 || !(int) $kr['is_active']): ?>
    <p class="text-sm text-slate-500">This assignment already covers a single term (or is inactive) — nothing to do.</p>
  <?php else: ?>
  <form method="get" class="flex flex-wrap items-end gap-3 mb-4">
    <input type="hidden" name="keep_term" value="<?= (int) $kr['id'] ?>">
    <label class="text-sm">Term to keep
      <select name="keep" class="block mt-1 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg" onchange="this.form.submit()">
        <option value="0">— choose —</option>
        <?php for ($t = 1; $t <= 3; $t++): ?><option value="<?= $t ?>" <?= $keepTerm['keep'] === $t ? 'selected' : '' ?>>Term <?= $t ?></option><?php endfor; ?>
      </select>
    </label>
    <noscript><button class="px-4 py-2 bg-slate-200 rounded-lg text-sm">Preview</button></noscript>
  </form>
  <?php if ($kc): ?>
  <table class="w-full text-sm mb-4 border border-slate-200 dark:border-slate-700">
    <thead class="bg-slate-50 dark:bg-slate-900 text-xs uppercase text-slate-500"><tr><th class="text-left px-3 py-2">Term</th><th class="text-left px-3 py-2">Status</th><th class="text-right px-3 py-2">Columns</th><th class="text-right px-3 py-2">Scores</th><th class="text-left px-3 py-2">What happens</th></tr></thead>
    <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
    <?php foreach ($kc['terms'] as $t => $info): $isKeep = $t === $keepTerm['keep']; ?>
      <tr class="<?= $isKeep ? 'bg-emerald-50 dark:bg-emerald-900/20' : '' ?>">
        <td class="px-3 py-2 font-medium">Term <?= $t ?></td>
        <td class="px-3 py-2"><?= h(STATUS_LABELS[$info['status']] ?? $info['status']) ?></td>
        <td class="px-3 py-2 text-right"><?= $info['items'] ?></td>
        <td class="px-3 py-2 text-right"><?= $info['scores'] ?></td>
        <td class="px-3 py-2"><?= $isKeep ? '<span class="text-emerald-700 dark:text-emerald-400">Kept — untouched</span>' : ($info['items'] || $info['scores'] ? '<span class="text-red-600 dark:text-red-400">Released — columns &amp; scores deleted</span>' : 'Released') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($kc['keep_empty']): ?>
    <p class="text-sm text-amber-700 dark:text-amber-400 mb-3">⚠ Term <?= $keepTerm['keep'] ?> has no scores yet. Make sure this is the right term to keep.</p>
  <?php endif; ?>
  <?php if (!$kc['ok']): ?>
    <p class="text-sm text-red-600 dark:text-red-400"><?= h($kc['error']) ?></p>
  <?php else: ?>
  <form method="post" onsubmit="return confirm('Release the other terms? Their columns and scores will be permanently deleted.');" class="flex flex-wrap items-end gap-3">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="keep_term">
    <input type="hidden" name="id" value="<?= (int) $kr['id'] ?>">
    <input type="hidden" name="keep" value="<?= $keepTerm['keep'] ?>">
    <label class="text-sm">Type <strong>RELEASE</strong> to confirm
      <input type="text" name="confirm_word" autocomplete="off" class="block mt-1 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
    </label>
    <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-sm font-medium">Keep Term <?= $keepTerm['keep'] ?> only</button>
  </form>
  <?php endif; ?>
  <?php endif; ?>
  <?php endif; ?>
  <a href="<?= h(url('/admin/assignments.php?teacher_id=' . (int) $kr['teacher_id'])) ?>" class="inline-block mt-4 text-sm text-slate-500 hover:underline">Cancel</a>
</div>
<?php endif; ?>
<a href="<?= h(url('/admin/bulk_assign.php')) ?>" class="flex items-center justify-between gap-4 bg-accent-600 hover:bg-accent-700 text-white rounded-xl shadow-sm p-6 mb-6 transition-colors">
  <div>
    <div class="font-semibold text-lg mb-1">Bulk Assign</div>
    <div class="text-sm text-accent-100">Assign one teacher to many sections at once — the fastest way to set up assignments. Recommended over adding them one at a time.</div>
  </div>
  <span class="flex-shrink-0"><?= icon_svg('arrow-right', 'w-6 h-6') ?></span>
</a>

<details class="mb-6" <?= $editing ? 'open' : '' ?>>
  <summary class="cursor-pointer select-none text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 mb-2"><?= $editing ? 'Edit Assignment' : 'Or add a single assignment manually' ?></summary>
  <div class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-sm p-6 max-w-lg mt-2">
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editing ? 'update' : 'create' ?>">
      <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">School year</label>
      <select name="school_year_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($schoolYears, 'id', 'year_label', $editing['school_year_id'] ?? (active_school_year()['id'] ?? null)) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Section</label>
      <?php $curSectionId = (string) ($editing['section_id'] ?? ''); ?>
      <select name="section_id" required data-special-target="assignment-major-field" class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?php foreach ($sectionLabels as $sl): ?>
          <option value="<?= h($sl['id']) ?>" data-special="<?= $sl['is_special_program'] ?>" <?= (string) $sl['id'] === $curSectionId ? 'selected' : '' ?>><?= h($sl['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Subject</label>
      <select name="subject_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($subjects, 'id', 'subject_name', $editing['subject_id'] ?? null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Teacher</label>
      <select name="teacher_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg js-searchable" data-placeholder="Search teachers…">
        <?= select_options($teachers, 'id', 'full_name', $editing['teacher_id'] ?? null) ?>
      </select>
      <div id="assignment-major-field" hidden class="mb-4">
        <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Major</label>
        <select name="major_id" data-major-select="#assignment-sex-scope" class="w-full px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
          <option value="">Not major-specific</option>
          <?= select_options($majors, 'id', 'major_name', $editing['major_id'] ?? null) ?>
        </select>
        <p class="text-xs text-slate-400 dark:text-slate-500 mt-1">Special Program section only — restricts this subject to students of the chosen major, so several teachers can each cover one major of the same subject/section. Leave blank for a subject every student in this section takes.</p>
      </div>
      <div class="grid grid-cols-2 gap-3 mb-4">
        <div>
          <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Term</label>
          <?php $curTermScope = (int) ($editing['term_scope'] ?? 0); ?>
          <select name="term_scope" class="w-full px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
            <option value="0" <?= $curTermScope === 0 ? 'selected' : '' ?>>All Terms (default)</option>
            <option value="1" <?= $curTermScope === 1 ? 'selected' : '' ?>>Term 1</option>
            <option value="2" <?= $curTermScope === 2 ? 'selected' : '' ?>>Term 2</option>
            <option value="3" <?= $curTermScope === 3 ? 'selected' : '' ?>>Term 3</option>
          </select>
        </div>
        <div>
          <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Applies To</label>
          <?php $curSexScope = $editing['sex_scope'] ?? 'ALL'; ?>
          <select name="sex_scope" id="assignment-sex-scope" class="w-full px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
            <option value="ALL" <?= $curSexScope === 'ALL' ? 'selected' : '' ?>>All Students</option>
            <option value="M" <?= $curSexScope === 'M' ? 'selected' : '' ?>>Male Only</option>
            <option value="F" <?= $curSexScope === 'F' ? 'selected' : '' ?>>Female Only</option>
            <?php if ($curSexScope === 'MIX'): ?><option value="MIX" selected>Mix (specific students)</option><?php endif; ?>
          </select>
        </div>
      </div>
      <?php if ($editing && $editing['sex_scope'] === 'MIX'): ?>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Students</label>
      <div class="border border-slate-200 dark:border-slate-700 rounded-lg p-2 mb-4 max-h-64 overflow-y-auto">
        <?= render_student_picker($editingMixRoster, $editingMixCoveredBy, $editingMixCheckedIds, 'student_ids') ?>
      </div>
      <?php else: ?>
      <p class="text-xs text-slate-400 dark:text-slate-500 mb-4">Only needed when a subject changes teachers mid-year or is split by sex (e.g. TLE) — leave both at their defaults otherwise. To create a new Mix (specific-students) assignment, use "Or create a Mix assignment" below — this form can't switch an existing row to Mix.</p>
      <?php endif; ?>
      <div class="flex gap-2">
        <button type="submit" class="bg-accent-600 hover:bg-accent-700 text-white font-medium px-4 py-2 rounded-lg text-sm"><?= $editing ? 'Save Changes' : 'Add' ?></button>
        <?php if ($editing): ?><a href="<?= h(url('/admin/assignments.php')) ?>" class="px-4 py-2 rounded-lg text-sm text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700">Cancel</a><?php endif; ?>
      </div>
    </form>
  </div>
</details>

<?php if (!$editing): ?>
<details class="mb-6" <?= $mixPreview ? 'open' : '' ?>>
  <summary class="cursor-pointer select-none text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 mb-2">Or create a Mix (specific students) assignment</summary>
  <div class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-sm p-6 max-w-lg mt-2">
    <?php if (!$mixPreview): ?>
    <p class="text-xs text-slate-400 dark:text-slate-500 mb-4">For a teacher covering a hand-picked, mixed-sex subset of a section — not all students, and not cleanly "male only" or "female only". Pick the school year/section/subject/teacher/term first, then you'll choose exactly which students on the next step.</p>
    <form method="get">
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">School year</label>
      <select name="pv_school_year_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($schoolYears, 'id', 'year_label', active_school_year()['id'] ?? null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Section</label>
      <select name="pv_section_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($sectionLabels, 'id', 'label', null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Subject</label>
      <select name="pv_subject_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($subjects, 'id', 'subject_name', null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Teacher</label>
      <select name="pv_teacher_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg js-searchable" data-placeholder="Search teachers…">
        <?= select_options($teachers, 'id', 'full_name', null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Term</label>
      <select name="pv_term_scope" class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <option value="0">All Terms (default)</option>
        <option value="1">Term 1</option>
        <option value="2">Term 2</option>
        <option value="3">Term 3</option>
      </select>
      <button type="submit" class="bg-accent-600 hover:bg-accent-700 text-white font-medium px-4 py-2 rounded-lg text-sm">Continue</button>
    </form>
    <?php else: ?>
    <?php if (!$mixPreview['bucket']['mix_available']): ?>
    <p class="text-sm text-rose-600 dark:text-rose-400 mb-4">Every student in this section is already covered for this term — nothing left to pick.</p>
    <?php else: ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <input type="hidden" name="school_year_id" value="<?= $mixPreview['school_year_id'] ?>">
      <input type="hidden" name="section_id" value="<?= $mixPreview['section_id'] ?>">
      <input type="hidden" name="subject_id" value="<?= $mixPreview['subject_id'] ?>">
      <input type="hidden" name="teacher_id" value="<?= $mixPreview['teacher_id'] ?>">
      <input type="hidden" name="term_scope" value="<?= $mixPreview['term_scope'] ?>">
      <input type="hidden" name="sex_scope" value="MIX">
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Students</label>
      <div class="border border-slate-200 dark:border-slate-700 rounded-lg p-2 mb-4 max-h-64 overflow-y-auto">
        <?= render_student_picker($mixPreview['roster'], $mixPreview['bucket']['covered_by'], [], 'student_ids') ?>
      </div>
      <button type="submit" class="bg-accent-600 hover:bg-accent-700 text-white font-medium px-4 py-2 rounded-lg text-sm">Create Mix Assignment</button>
    </form>
    <?php endif; ?>
    <a href="<?= h(url('/admin/assignments.php')) ?>" class="inline-block mt-3 text-xs text-slate-500 dark:text-slate-400 hover:underline">&larr; Start over</a>
    <?php endif; ?>
  </div>
</details>
<?php endif; ?>

<details class="mb-6">
  <summary class="cursor-pointer select-none text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 mb-2">Or mark a teacher as eligible to self-claim classes</summary>
  <div class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-sm p-6 max-w-lg mt-2">
    <p class="text-xs text-slate-400 dark:text-slate-500 mb-4">Lets a teacher pick their own sections/terms for this subject and grade level from their own dashboard, instead of you creating each assignment row yourself — useful for a subject like TLE that has many teachers split by term or by sex. This does not create an assignment by itself.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="eligibility_create">
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Teacher</label>
      <select name="teacher_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg js-searchable" data-placeholder="Search teachers…">
        <?= select_options($teachers, 'id', 'full_name', null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Subject</label>
      <select name="subject_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($subjects, 'id', 'subject_name', null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">Grade Level</label>
      <select name="grade_level_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($gradeLevels, 'id', 'name', null) ?>
      </select>
      <label class="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">School year</label>
      <select name="school_year_id" required class="w-full mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg">
        <?= select_options($schoolYears, 'id', 'year_label', active_school_year()['id'] ?? null) ?>
      </select>
      <button type="submit" class="bg-accent-600 hover:bg-accent-700 text-white font-medium px-4 py-2 rounded-lg text-sm">Add Eligibility</button>
    </form>
  </div>
</details>

<details class="mb-6">
  <summary class="cursor-pointer select-none text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 mb-2">Or find who's teaching a section</summary>
  <div class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-sm p-6 mt-2">
    <p class="text-xs text-slate-400 dark:text-slate-500 mb-3">Every assignment across every teacher, searchable by section, subject, or teacher — useful for tracing a section that was self-claimed by the wrong teacher.</p>
    <input type="text" id="section-lookup-search" placeholder="Search by section, subject, or teacher…" class="w-full max-w-sm mb-4 px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg text-sm">
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 dark:bg-slate-900 text-slate-500 dark:text-slate-400 text-xs uppercase">
          <tr>
            <th class="text-left px-4 py-3">Year</th>
            <th class="text-left px-4 py-3">Section</th>
            <th class="text-left px-4 py-3">Subject</th>
            <th class="text-left px-4 py-3">Teacher</th>
            <th class="text-left px-4 py-3">Term</th>
            <th class="text-left px-4 py-3">Applies To</th>
            <th class="text-left px-4 py-3">Origin</th>
            <th class="text-left px-4 py-3">Status</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
          <?php foreach ($assignments as $a): ?>
          <tr class="js-section-lookup-row" data-search="<?= h($a['grade_level'] . ' ' . $a['section_name'] . ' ' . $a['subject_name'] . ' ' . $a['teacher_name']) ?>">
            <td class="px-4 py-3 text-slate-500 dark:text-slate-400"><?= h($a['year_label']) ?></td>
            <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><?= h($a['grade_level'] . ' - ' . $a['section_name']) ?></td>
            <td class="px-4 py-3 font-medium"><?= h($a['subject_name']) ?></td>
            <td class="px-4 py-3"><a href="<?= h(url('/admin/assignments.php?teacher_id=' . $a['teacher_id'])) ?>" class="text-accent-600 dark:text-accent-400 hover:underline"><?= h($a['teacher_name']) ?></a></td>
            <td class="px-4 py-3 text-slate-500 dark:text-slate-400"><?= (int) $a['term_scope'] === 0 ? 'All Terms' : 'Term ' . (int) $a['term_scope'] ?></td>
            <td class="px-4 py-3 text-slate-500 dark:text-slate-400"><?php
              if ($a['major_name'] !== null) {
                  echo h($a['major_name']) . ' major';
              } else {
                  echo match ($a['sex_scope']) {
                      'ALL' => 'All Students',
                      'M' => 'Male Only',
                      'F' => 'Female Only',
                      'MIX' => 'Mix (' . (int) $a['mix_claim_count'] . ' students)',
                      default => h($a['sex_scope']),
                  };
              }
            ?></td>
            <td class="px-4 py-3"><?= $a['created_via'] === 'self_claim' ? '<span class="text-amber-600 dark:text-amber-400">Self-claimed</span>' : '<span class="text-slate-400 dark:text-slate-500">Admin</span>' ?></td>
            <td class="px-4 py-3"><?= $a['is_active'] ? '<span class="text-emerald-600 dark:text-emerald-400">Active</span>' : '<span class="text-slate-400 dark:text-slate-500">Inactive</span>' ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$assignments): ?>
          <tr><td colspan="8" class="px-4 py-6 text-center text-slate-400 dark:text-slate-500">No assignments yet.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</details>
<script>
window.addEventListener('DOMContentLoaded', function () {
  initSectionLookupSearch();
  initSpecialSectionToggle();
  initMajorSexScopeLock();
});
</script>

<?php if ($viewTeacherId && ($viewTeacherAssignments || $viewTeacherEligibility)): ?>
<a href="<?= h(url('/admin/assignments.php')) ?>" class="inline-block mb-4 text-sm text-accent-600 dark:text-accent-400 hover:underline">&larr; Back to Teachers</a>
<h2 class="text-sm font-semibold text-slate-600 dark:text-slate-300 mb-3"><?= h($viewTeacherName ?? '') ?>'s Assignments</h2>

<?php if ($viewTeacherEligibility): ?>
<div class="mb-4 flex flex-wrap gap-2">
  <?php foreach ($viewTeacherEligibility as $e): ?>
  <span class="inline-flex items-center gap-2 bg-slate-100 dark:bg-slate-700 border border-slate-200 dark:border-slate-700 rounded-full pl-3 pr-1 py-1 text-xs">
    <span class="<?= $e['is_active'] ? 'text-slate-700 dark:text-slate-200' : 'text-slate-400 dark:text-slate-500 line-through' ?>">Eligible: <?= h($e['subject_name'] . ' · ' . $e['grade_level'] . ' · ' . $e['year_label']) ?></span>
    <form method="post" class="inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="eligibility_toggle_active">
      <input type="hidden" name="id" value="<?= (int) $e['id'] ?>">
      <button type="submit" class="text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 px-1.5 py-0.5 rounded-full hover:bg-slate-200 dark:hover:bg-slate-600 text-[10px] uppercase font-medium"><?= $e['is_active'] ? 'Deactivate' : 'Activate' ?></button>
    </form>
  </span>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($viewTeacherAssignments): ?>
<div class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-sm overflow-hidden">
  <table class="w-full text-sm">
    <thead class="bg-slate-50 dark:bg-slate-900 text-slate-500 dark:text-slate-400 text-xs uppercase">
      <tr><th class="text-left px-4 py-3">Year</th><th class="text-left px-4 py-3">Section</th><th class="text-left px-4 py-3">Subject</th><th class="text-left px-4 py-3">Term</th><th class="text-left px-4 py-3">Applies To</th><th class="text-left px-4 py-3">Status</th><th class="px-4 py-3"></th></tr>
    </thead>
    <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
      <?php foreach ($viewTeacherAssignments as $a): ?>
      <tr>
        <td class="px-4 py-3 text-slate-500 dark:text-slate-400"><?= h($a['year_label']) ?></td>
        <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><?= h($a['grade_level'] . ' - ' . $a['section_name']) ?></td>
        <td class="px-4 py-3 font-medium"><?= h($a['subject_name']) ?></td>
        <td class="px-4 py-3 text-slate-500 dark:text-slate-400"><?= (int) $a['term_scope'] === 0 ? 'All Terms' : 'Term ' . (int) $a['term_scope'] ?></td>
        <td class="px-4 py-3 text-slate-500 dark:text-slate-400"><?php
          echo match ($a['sex_scope']) {
              'ALL' => 'All Students',
              'M' => 'Male Only',
              'F' => 'Female Only',
              'MIX' => 'Mix (' . (int) $a['mix_claim_count'] . ' students)',
              default => h($a['sex_scope']),
          };
        ?></td>
        <td class="px-4 py-3"><?= $a['is_active'] ? '<span class="text-emerald-600 dark:text-emerald-400">Active</span>' : '<span class="text-slate-400 dark:text-slate-500">Inactive</span>' ?></td>
        <td class="px-4 py-3 text-right space-x-2">
          <a href="<?= h(url('/admin/assignments.php?edit=' . $a['id'])) ?>" class="text-accent-600 dark:text-accent-400 hover:underline">Edit</a>
          <?php if ((int) $a['term_scope'] === 0 && $a['is_active']): ?>
          <a href="<?= h(url('/admin/assignments.php?keep_term=' . $a['id'])) ?>#keep-term" class="text-amber-600 dark:text-amber-400 hover:underline">Keep one term…</a>
          <?php endif; ?>
          <form method="post" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle_active">
            <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
            <button type="submit" class="text-slate-500 dark:text-slate-400 hover:underline"><?= $a['is_active'] ? 'Deactivate' : 'Activate' ?></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php else: ?>
<div class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-sm px-4 py-8 text-center text-slate-400 dark:text-slate-500 text-sm">No assignments yet — only eligibility tags.</div>
<?php endif; ?>
<?php else: ?>
<div class="mb-4 max-w-sm">
  <input type="text" id="assignment-teacher-search" placeholder="Search teachers…" class="w-full px-3 py-2 border border-slate-300 dark:border-slate-600 rounded-lg text-sm">
</div>
<div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
  <?php foreach ($teacherSummaries as $t): ?>
  <a href="<?= h(url('/admin/assignments.php?teacher_id=' . $t['teacher_id'])) ?>"
     class="js-assignment-teacher-card block bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-sm p-5 hover:border-accent-300 hover:shadow-md transition-shadow"
     data-search="<?= h($t['teacher_name']) ?>">
    <div class="flex items-center gap-3 mb-4">
      <div class="w-11 h-11 rounded-full <?= avatar_color($t['teacher_id']) ?> text-white flex items-center justify-center text-sm font-semibold flex-shrink-0"><?= h(avatar_initials($t['teacher_name'])) ?></div>
      <div class="min-w-0">
        <div class="font-semibold text-slate-800 dark:text-slate-100 truncate"><?= h($t['teacher_name']) ?></div>
        <div class="text-xs text-slate-500 dark:text-slate-400"><?= count($t['subjects']) ?> subject<?= count($t['subjects']) === 1 ? '' : 's' ?> · <?= count($t['sections']) ?> section<?= count($t['sections']) === 1 ? '' : 's' ?></div>
      </div>
    </div>
    <div class="flex items-center justify-between">
      <div class="text-xs">
        <span class="font-semibold text-slate-700 dark:text-slate-200"><?= $t['active'] ?></span> <span class="text-slate-500 dark:text-slate-400">active</span>
        <?php if ($t['total'] > $t['active']): ?><span class="text-slate-400 dark:text-slate-500"> · <?= $t['total'] - $t['active'] ?> inactive</span><?php endif; ?>
      </div>
      <span class="text-accent-600 dark:text-accent-400"><?= icon_svg('arrow-right', 'w-4 h-4') ?></span>
    </div>
  </a>
  <?php endforeach; ?>
  <?php if (!$teacherSummaries): ?>
  <div class="text-slate-400 dark:text-slate-500 text-sm">No assignments yet.</div>
  <?php endif; ?>
</div>
<script>
window.addEventListener('DOMContentLoaded', function () {
  initAssignmentTeacherSearch();
});
</script>
<?php endif; ?>
<?php render_footer(); ?>
