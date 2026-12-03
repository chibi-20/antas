<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/helpers.php';

$sectionId = (int) ($_GET['section_id'] ?? 0);
$term = (int) ($_GET['term'] ?? 1);
if ($term < 1 || $term > 3) {
    $term = 1;
}
$mode = ($_GET['mode'] ?? '4up') === '2up' ? '2up' : '4up';

$section = require_own_section($sectionId);
$pdo = db();
$data = get_consolidated_data($sectionId, (int) $section['school_year_id'], $term);
$year = active_school_year();

// Only fetched in 2up mode — the 4up layout never shows remarks at all. Every term up through
// the one being viewed, so switching to Term 2/3 doesn't lose Term 1's remark — it stays
// visible, stacked below, each labeled with its own term badge. Signatures get one line per
// term for the same reason (see the loop in render_card_slip_inner()).
$remarksByStudent = [];
if ($mode === '2up' && $data['students']) {
    $placeholders = implode(',', array_fill(0, count($data['students']), '?'));
    $termsPlaceholders = implode(',', array_fill(0, $term, '?'));
    $stmt = $pdo->prepare("SELECT student_id, term, remark_text FROM student_term_remarks
        WHERE term IN ($termsPlaceholders) AND school_year_id = ? AND student_id IN ($placeholders)");
    $stmt->execute(array_merge(range(1, $term), [$section['school_year_id']], array_column($data['students'], 'id')));
    foreach ($stmt->fetchAll() as $row) {
        $remarksByStudent[(int) $row['student_id']][(int) $row['term']] = $row['remark_text'];
    }
}

/**
 * Renders one slip's shared inner markup — used by both the 4-per-sheet and 2-per-sheet loops
 * below so they can never quietly drift apart into two different-looking slips.
 * $remarksByTerm null means "don't render a remarks/signature column at all, and don't split
 * the slip into halves" (4up mode); an array (term => text, possibly with gaps) means "render
 * one remark entry AND one labeled Parent/Guardian signature line per term through the one
 * being viewed" (2up mode) — the whole slip is then explicitly split left/right into a grades
 * half (header/student/table/footer/legend) and a remarks half (.print-page-2up's own CSS
 * gives each exactly 50% of the slip's width), rather than letting the grades table's old
 * flex:1 stretch fill whatever space happened to be left over in an unpredictable spot.
 */
function render_card_slip_inner(array $student, array $section, array $data, int $term, string $yearLabel, ?array $remarksByTerm): void
{
    $isTwoUp = $remarksByTerm !== null;
    ?>
    <div class="<?= $isTwoUp ? 'slip-grades' : '' ?>">
    <div class="slip-header">
      <img src="<?= h(url('/assets/img/school_logo.png')) ?>" alt="" class="slip-logo" onerror="this.style.display='none'">
      <div class="slip-header-text">
        <div class="slip-deped-line">Republic of the Philippines</div>
        <div class="slip-deped-line">Department of Education</div>
        <div class="slip-deped-line">Region IV-A (CALABARZON)</div>
        <div class="slip-deped-line">Schools Division of Biñan City</div>
        <div class="slip-school-name">Jacobo Z. Gonzales Memorial National High School</div>
        <div class="slip-title">Term Grade Slip</div>
        <div class="slip-sub"><?= h($yearLabel) ?> · Term <?= $term ?></div>
      </div>
    </div>
    <div class="slip-student">
      <div><strong><?= h($student['full_name']) ?></strong></div>
      <div>LRN: <?= h($student['lrn']) ?></div>
      <div><?= h($section['grade_level'] . ' - ' . $section['section_name']) ?></div>
    </div>
    <table class="slip-table">
      <thead>
        <tr>
          <th>Subject</th>
          <?php for ($t = 1; $t <= $term; $t++): ?><th>T<?= $t ?></th><?php endfor; ?>
          <?php if ($term === 3): ?><th>Final</th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($data['subjects'] as $subject): ?>
        <?php
            $studentAssignment = subject_assignment_for_student($subject, $student);
            $studentStatus = $studentAssignment['status'] ?? $subject['status'];
        ?>
        <tr>
          <td class="<?= $subject['is_child'] ? 'italic pl-3' : '' ?>"><?= h($subject['subject_name']) ?></td>
          <?php for ($t = 1; $t <= $term; $t++): $g = grade_whole($data['gradesByTerm'][$t][$student['id']][$subject['subject_id']] ?? null); ?>
          <td class="<?= $g !== null ? grade_display_class((float) $g) : '' ?>">
            <?php if ($t === $term && $studentStatus !== 'published'): ?>
              <span class="pending">Pending</span>
            <?php elseif ($g === null): ?>
              —
            <?php else: ?>
              <?= h($g) ?><span class="descriptor">(<?= h(grade_descriptor_letter((float) $g)) ?>)</span>
            <?php endif; ?>
          </td>
          <?php endfor; ?>
          <?php if ($term === 3): $fg = grade_whole($data['finalGrades'][$student['id']][$subject['subject_id']] ?? null); ?>
          <td class="<?= $fg !== null ? grade_display_class((float) $fg) : '' ?>">
            <?php if ($fg === null): ?><strong>—</strong><?php else: ?>
              <strong><?= h($fg) ?></strong><span class="descriptor">(<?= h(grade_descriptor_letter((float) $fg)) ?>)</span>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php $avg = grade_whole($data['averages'][$student['id']]['average'] ?? null); ?>
    <div class="slip-footer">
      <div>General Average: <strong class="<?= $avg !== null ? grade_display_class((float) $avg) : '' ?>"><?= $avg !== null ? h($avg) : '—' ?></strong><?php if ($avg !== null): ?><span class="descriptor">(<?= h(grade_descriptor_letter((float) $avg)) ?>)</span><?php endif; ?></div>
    </div>
    <div class="slip-legend"><?= h(GRADE_DESCRIPTOR_LEGEND) ?></div>
    </div>
    <?php if ($isTwoUp): ?>
    <div class="slip-remarks-block">
      <div class="slip-remarks-history">
        <?php for ($t = 1; $t <= $term; $t++): $rt = $remarksByTerm[$t] ?? ''; ?>
        <div class="slip-remarks-entry">
          <div class="slip-remarks-label">Teacher's Comments / Remarks <span class="slip-remarks-term-badge">Term <?= $t ?></span></div>
          <div class="slip-remarks-row"><?= $rt !== '' ? h($rt) : '—' ?></div>
        </div>
        <?php endfor; ?>
      </div>
      <div class="slip-signatures">
        <div class="slip-remarks-label">Parent's/Guardian's Signature</div>
        <?php for ($t = 1; $t <= $term; $t++): ?>
        <div class="slip-signature-row">
          <span class="slip-remarks-term">T<?= $t ?>:</span> <span class="slip-signature-line"></span>
        </div>
        <?php endfor; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php
}

$pages4 = array_chunk($data['students'], 4);
$pages2 = array_chunk($data['students'], 2);

render_header($section['grade_level'] . ' - ' . $section['section_name'] . ' · Card Slips');
?>
<div class="flex flex-wrap items-center justify-between gap-3 mb-6 no-print">
  <div class="flex flex-wrap items-center gap-2 sm:gap-4">
    <form method="get" class="flex gap-1">
      <input type="hidden" name="section_id" value="<?= $sectionId ?>">
      <input type="hidden" name="mode" value="<?= h($mode) ?>">
      <?php for ($t = 1; $t <= 3; $t++): ?>
        <button type="submit" name="term" value="<?= $t ?>" class="px-3 py-1.5 rounded-lg text-sm <?= $t === $term ? 'bg-accent-600 text-white' : 'bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700' ?>">Term <?= $t ?></button>
      <?php endfor; ?>
    </form>
    <form method="get" class="flex gap-1">
      <input type="hidden" name="section_id" value="<?= $sectionId ?>">
      <input type="hidden" name="term" value="<?= $term ?>">
      <button type="submit" name="mode" value="4up" class="px-3 py-1.5 rounded-lg text-sm <?= $mode === '4up' ? 'bg-accent-600 text-white' : 'bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700' ?>">4 per sheet</button>
      <button type="submit" name="mode" value="2up" class="px-3 py-1.5 rounded-lg text-sm <?= $mode === '2up' ? 'bg-accent-600 text-white' : 'bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700' ?>">2 per sheet (with remarks)</button>
    </form>
  </div>
  <div class="flex gap-2">
    <button id="download-pdf" type="button" class="px-4 py-2 rounded-lg text-sm bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 font-medium flex items-center gap-1.5"><?= icon_svg('download', 'w-4 h-4') ?> Download PDF</button>
    <button onclick="window.print()" class="px-4 py-2 rounded-lg text-sm bg-accent-600 hover:bg-accent-700 text-white font-medium">Print</button>
  </div>
</div>

<?php // Mode switching reloads the page (same GET-and-reload pattern as the Term buttons), so
// only the active mode's markup is ever built or sent to the browser — never both at once. ?>
<?php // On a phone the paper-sized slips scroll sideways inside this box instead of being cut off;
// it never clips in print or while the PDF is being captured (.slip-preview in app.css). ?>
<div id="slip-preview" class="slip-preview">
<?php if ($mode === '4up'): ?>
<?php foreach ($pages4 as $page): ?>
<div class="print-page">
  <?php foreach ($page as $student): ?>
  <div class="slip">
    <?php render_card_slip_inner($student, $section, $data, $term, $year['year_label'] ?? '', null); ?>
  </div>
  <?php endforeach; ?>
  <?php for ($i = count($page); $i < 4; $i++): ?>
    <div class="slip slip-empty"></div>
  <?php endfor; ?>
</div>
<?php endforeach; ?>
<?php else: ?>
<?php foreach ($pages2 as $page): ?>
<div class="print-page-2up">
  <?php foreach ($page as $student): ?>
  <div class="slip">
    <?php render_card_slip_inner($student, $section, $data, $term, $year['year_label'] ?? '', $remarksByStudent[$student['id']] ?? []); ?>
  </div>
  <?php endforeach; ?>
  <?php for ($i = count($page); $i < 2; $i++): ?>
    <div class="slip slip-empty"></div>
  <?php endfor; ?>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>

<?php if (!$data['students']): ?>
<p class="text-slate-400 dark:text-slate-500 text-sm no-print">No students in this section yet.</p>
<?php endif; ?>
<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js"></script>
<script>
(function () {
  var btn = document.getElementById('download-pdf');
  if (!btn) return;
  var mode = <?= json_encode($mode) ?>;
  var fileName = <?= json_encode(strtolower(preg_replace('/[^a-z0-9]+/i', '-', $section['grade_level'] . '-' . $section['section_name'])) . '-term' . $term) ?> + (mode === '2up' ? '-2up-with-remarks' : '-card-slips') + '.pdf';

  btn.addEventListener('click', async function () {
    var originalLabel = btn.innerHTML;
    btn.disabled = true;
    btn.textContent = 'Generating PDF…';
    try {
      // Renders each on-screen page (the same layout used for printing) to an image and drops
      // it onto its own PDF page — no server-side PDF library needed. Only the active mode's
      // markup is ever in the DOM (see the PHP above), so no scoping is needed here.
      var pages = document.querySelectorAll('.print-page, .print-page-2up');
      document.getElementById('slip-preview')?.classList.add('capturing');
      var pdf = new window.jspdf.jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait' });
      for (var i = 0; i < pages.length; i++) {
        var canvas = await html2canvas(pages[i], { scale: 2, backgroundColor: '#ffffff' });
        var imgData = canvas.toDataURL('image/jpeg', 0.95);
        var targetWidthMm = 190;
        var targetHeightMm = targetWidthMm * (canvas.height / canvas.width);
        var x = (210 - targetWidthMm) / 2;
        var y = 10;
        if (i > 0) pdf.addPage();
        pdf.addImage(imgData, 'JPEG', x, y, targetWidthMm, targetHeightMm);
      }
      pdf.save(fileName);
    } catch (err) {
      alert('Could not generate the PDF: ' + err.message);
    } finally {
      document.getElementById('slip-preview')?.classList.remove('capturing');
      btn.disabled = false;
      btn.innerHTML = originalLabel;
    }
  });
})();
</script>
<?php render_footer(); ?>
