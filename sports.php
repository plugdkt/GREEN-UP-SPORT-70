<?php
require_once __DIR__ . '/config/auth.php';

$sports = $pdo->query("
    SELECT s.*,
           (SELECT COUNT(*) FROM sport_members sm WHERE sm.sport_id = s.id) AS member_count,
           (SELECT COALESCE(SUM(smr.qty * mi.unit_price), 0)
            FROM sport_medical_requests smr
            JOIN medical_items mi ON mi.id = smr.medical_item_id
            WHERE smr.sport_id = s.id AND smr.qty > 0 AND mi.item_code NOT IN ('M21','M22','M23','M24')) AS med_total,
           (SELECT COALESCE(SUM(sfr.qty * fi.unit_price), 0)
            FROM sport_food_drink_requests sfr
            JOIN food_drink_items fi ON fi.id = sfr.food_item_id
            WHERE sfr.sport_id = s.id AND sfr.qty > 0) AS food_total,
           (SELECT COALESCE(SUM(mr.qty * mr.unit_price), 0)
            FROM material_requests mr
            WHERE mr.sport_id = s.id) AS mat_total
    FROM sports s
    ORDER BY s.sport_no ASC
")->fetchAll();

$schedules = $pdo->query("
    SELECT ms.*, COALESCE(s.sport_name, ms.team_division) AS sport_name
    FROM match_schedules ms
    LEFT JOIN sports s ON s.id = ms.sport_id
    ORDER BY ms.match_date ASC, ms.start_time ASC, ms.id ASC
")->fetchAll();

$grouped_matches = [];
foreach ($schedules as $m) {
    $grouped_matches[$m['match_date']][] = $m;
}

$page_title   = 'UP SPORT 2027 · รายงานตารางแข่งขันและงบ 11 ชนิดกีฬา';
$page_crumb   = 'รายงานตารางการแข่งขันและงบประมาณ 11 ชนิดกีฬา';
$page_heading = 'รายงานตารางแข่งขัน & งบประมาณ 11 ชนิดกีฬา';
$page_desc    = 'แสดงกำหนดการลงสนามของทัพสีเขียวและสรุปงบประมาณประจำชนิดกีฬาทั้ง 11 ชนิดกีฬา';
$page_icon    = '📅';

require_once __DIR__ . '/includes/header.php';
?>

<!-- 1. ตารางการแข่งขันทัพสีเขียว (สไตล์ UPSPORT2027) -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
    <div>
      <h2 style="font-size:1.2rem; font-weight:800;">1. โปรแกรมการแข่งขันทัพสีเขียว (แยกตามวันที่แข่งขัน)</h2>
      <p style="font-size:0.84rem; color:var(--muted);">ตารางเบื้องต้น อาจมีการปรับวัน เวลา และคู่แข่งขันตามประกาศของมหาวิทยาลัย</p>
    </div>
    <?php if (is_admin_logged_in()): ?>
      <a href="admin.php?tab=matches" class="btn-primary btn-sm">⚙️ จัดการตารางแข่งในหน้า Admin ›</a>
    <?php endif; ?>
  </div>

  <?php foreach ($grouped_matches as $m_date => $matches): ?>
    <div class="date-bar">
      <span>📅 วันที่ <?= h($m_date) ?> (<?= count($matches) ?> รายการแข่งขัน)</span>
    </div>
    <?php foreach ($matches as $m): ?>
      <div class="item-row">
        <div class="item-title-box">
          <div class="sport-circle-icon">🏅</div>
          <div>
            <div class="item-main-title"><?= h($m['opponent_color']) ?></div>
            <div class="item-sub-title"><?= h($m['sport_name']) ?><?= ($m['team_division'] && $m['team_division'] !== $m['sport_name']) ? ' · ' . h($m['team_division']) : '' ?></div>
          </div>
        </div>
        <div class="item-time">
          <?= substr(h($m['start_time']), 0, 5) ?><?= $m['end_time'] ? '–' . substr(h($m['end_time']), 0, 5) : '' ?> น.
        </div>
        <div class="item-venue"><?= h($m['venue']) ?></div>
        <div style="text-align:right;">
          <span class="status-pill"><?= h($m['round_name'] ?: 'ตามกำหนด') ?></span>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endforeach; ?>
</div>

<!-- 2. รายงานงบประมาณแยกตามชนิดกีฬา (11 ชนิดกีฬา) -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div>
      <h2 style="font-size:1.2rem; font-weight:800;">2. รายงานสรุปงบประมาณแยกตามชนิดกีฬา (11 ชนิดกีฬา)</h2>
      <p style="font-size:0.84rem; color:var(--muted);">สรุปวงเงินงบประมาณสนับสนุนแต่ละชนิดกีฬาของทัพสีเขียว</p>
    </div>
    <?php if (is_admin_logged_in()): ?>
      <a href="admin.php?tab=sports" class="btn-primary btn-sm">⚙️ แก้ไขงบกีฬาในหน้า Admin ›</a>
    <?php endif; ?>
  </div>

  <div style="overflow-x:auto;">
    <table class="up-table">
      <thead>
        <tr>
          <th>ที่</th>
          <th>ชนิดกีฬา</th>
          <th>ผู้จัดการทีม &amp; สังกัด</th>
          <th>สนามแข่งขันหลัก</th>
          <th style="text-align:center;">นักกีฬา</th>
          <th style="text-align:right;">🏥 เวชภัณฑ์</th>
          <th style="text-align:right;">🍱 อาหาร/ดื่ม</th>
          <th style="text-align:right;">📦 ค่าวัสดุ</th>
          <th style="text-align:right;">🟢 รวมงบ (บาท)</th>
        </tr>
      </thead>
      <tbody>
        <?php
        $grand_med = 0; $grand_food = 0; $grand_mat = 0; $grand_sport_total = 0;
        foreach ($sports as $sp):
          $id = (int)$sp['id'];
          $m_tot = (float)$sp['med_total'];
          $f_tot = (float)$sp['food_total'];
          $mat_t = (float)$sp['mat_total'];
          $sub_total = $m_tot + $f_tot + $mat_t;
          $grand_med += $m_tot; $grand_food += $f_tot; $grand_mat += $mat_t; $grand_sport_total += $sub_total;
        ?>
        <tr>
          <td><?= (int)$sp['sport_no'] ?></td>
          <td>
            <a href="athletes.php?sport_id=<?= $id ?>" style="font-weight:800; color:var(--green-dark);">
              <?= h($sp['sport_name']) ?>
            </a>
            <div style="font-size:0.75rem; color:var(--muted);"><?= h($sp['sport_type']) ?></div>
          </td>
          <td>
            <strong><?= h($sp['manager_name']) ?><?= $sp['sub_manager_name'] ? ' / ' . h($sp['sub_manager_name']) : '' ?></strong>
            <div style="font-size:0.76rem; color:var(--muted);"><?= h($sp['manager_unit']) ?> · <?= h(mask_phone($sp['manager_phone'], is_admin_logged_in())) ?></div>
          </td>
          <td><?= h($sp['default_venue']) ?></td>
          <td style="text-align:center;">
            <a href="athletes.php?sport_id=<?= $id ?>" class="status-pill info"><?= (int)$sp['member_count'] ?> คน</a>
          </td>
          <td style="text-align:right; color:<?= $m_tot > 0 ? '#047857' : 'var(--muted)' ?>;"><?= $m_tot > 0 ? number_format($m_tot) . ' ฿' : '-' ?></td>
          <td style="text-align:right; color:<?= $f_tot > 0 ? '#0284c7' : 'var(--muted)' ?>;"><?= $f_tot > 0 ? number_format($f_tot) . ' ฿' : '-' ?></td>
          <td style="text-align:right; color:<?= $mat_t > 0 ? '#b45309' : 'var(--muted)' ?>;"><?= $mat_t > 0 ? number_format($mat_t) . ' ฿' : '-' ?></td>
          <td style="text-align:right; font-weight:850; font-size:0.98rem; color:var(--green-dark);">
            <?= $sub_total > 0 ? number_format($sub_total) . ' ฿' : '-' ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr style="background:#dcfce7; font-weight:850; color:var(--green-dark);">
          <td colspan="5" style="text-align:right;">รวมงบประมาณทั้ง 11 ชนิดกีฬา</td>
          <td style="text-align:right; color:#047857;"><?= number_format($grand_med) ?> ฿</td>
          <td style="text-align:right; color:#0284c7;"><?= number_format($grand_food) ?> ฿</td>
          <td style="text-align:right; color:#b45309;"><?= number_format($grand_mat) ?> ฿</td>
          <td style="text-align:right; font-size:1.08rem;"><?= number_format($grand_sport_total) ?> ฿</td>
        </tr>
      </tfoot>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
