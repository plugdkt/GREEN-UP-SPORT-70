<?php
require_once __DIR__ . '/config/auth.php';

$categories = $pdo->query("SELECT * FROM budget_categories ORDER BY id ASC")->fetchAll();
$sports     = $pdo->query("SELECT * FROM sports ORDER BY sport_no ASC")->fetchAll();

// ดึงยอดจริงจากทั้ง 3 ระบบ (เวชภัณฑ์ M01-M20, อาหาร/เครื่องดื่ม F01-F10, ค่าวัสดุ) แยกตามชนิดกีฬา
$med_by_sport = $pdo->query("
    SELECT smr.sport_id, COALESCE(SUM(smr.qty * mi.unit_price), 0) AS total
    FROM sport_medical_requests smr
    JOIN medical_items mi ON mi.id = smr.medical_item_id
    WHERE smr.qty > 0 AND mi.item_code NOT IN ('M21','M22','M23','M24')
    GROUP BY smr.sport_id
")->fetchAll(PDO::FETCH_KEY_PAIR);

$food_by_sport = $pdo->query("
    SELECT sfr.sport_id, COALESCE(SUM(sfr.qty * fi.unit_price), 0) AS total
    FROM sport_food_drink_requests sfr
    JOIN food_drink_items fi ON fi.id = sfr.food_item_id
    WHERE sfr.qty > 0
    GROUP BY sfr.sport_id
")->fetchAll(PDO::FETCH_KEY_PAIR);

$mat_by_sport = $pdo->query("
    SELECT sport_id, COALESCE(SUM(qty * unit_price), 0) AS total
    FROM material_requests
    WHERE sport_id IS NOT NULL
    GROUP BY sport_id
")->fetchAll(PDO::FETCH_KEY_PAIR);

$mat_by_group = $pdo->query("
    SELECT group_label, COALESCE(SUM(qty * unit_price), 0) AS total
    FROM material_requests
    WHERE sport_id IS NULL AND group_label IS NOT NULL
    GROUP BY group_label
")->fetchAll(PDO::FETCH_KEY_PAIR);

// รวมยอด 11 ชนิดกีฬา (3.1 - 3.11) จาก 3 ระบบอัตโนมัติ
$sport_sum_med  = 0.0;
$sport_sum_food = 0.0;
$sport_sum_mat  = 0.0;
foreach ($sports as $sp) {
    $sid = (int)$sp['id'];
    $sport_sum_med  += (float)($med_by_sport[$sid] ?? 0);
    $sport_sum_food += (float)($food_by_sport[$sid] ?? 0);
    $sport_sum_mat  += (float)($mat_by_sport[$sid] ?? 0);
}
$sport_sum_total = $sport_sum_med + $sport_sum_food + $sport_sum_mat;

$unit_sums = $pdo->query("
    SELECT
        SUM(staff_count) AS total_staff,
        SUM(employee_count) AS total_emp,
        SUM(staff_count * 100) AS full_headcount_money,
        SUM(exec_support_pledged) AS total_exec_pledged,
        SUM(exec_support_received) AS total_exec_received,
        SUM(headcount_received) AS total_headcount_received
    FROM units
")->fetch();

$total_athletes = $pdo->query("SELECT COUNT(*) FROM sport_members")->fetchColumn();

$t1_realistic = (float)($unit_sums['total_exec_pledged'] ?: 80000);
$t2_realistic = 50000.0;
$t3_realistic = (float)($unit_sums['full_headcount_money'] ?: 51700);
$grand_realistic = $t1_realistic + $t2_realistic + $t3_realistic;

// ผูก group_label ของค่าวัสดุส่วนกลางเข้ากับฝ่ายงาน 1-6
$cat_to_mat_group = [
    'CAT_PARADE'  => 'ฝ่ายขบวนพาเหรด',
    'CAT_CHEER'   => 'ฝ่ายกองเชียร์และสแตนเชียร์',
    'CAT_MEDICAL' => 'ฝ่ายปฐมพยาบาล และยา',
    'CAT_FOOD'    => 'ฝ่ายอาหาร เครื่องดื่ม และซุ้มสวัสดิการ',
    'CAT_BUFFER'  => 'ส่วนกลางทัพสีเขียว',
];

// คำนวณยอดรวมแต่ละฝ่าย (เวชภัณฑ์ + อาหาร/ดื่ม + ค่าวัสดุ + งบจัดสรรเพิ่มจาก Admin)
$sum_med   = 0.0;
$sum_food  = 0.0;
$sum_mat   = 0.0;
$sum_extra = 0.0;
$cat_rows  = [];
$cat_tot_by_code = [];

foreach ($categories as $cat) {
    $code = (string)($cat['category_code'] ?? '');
    $is_sports = ($code === 'CAT_SPORTS');
    if ($is_sports) {
        $c_med   = $sport_sum_med;
        $c_food  = $sport_sum_food;
        $c_mat   = $sport_sum_mat;
        $c_extra = 0.0;
    } else {
        $c_med   = 0.0;
        $c_food  = 0.0;
        $glabel  = $cat_to_mat_group[$code] ?? '';
        $c_mat   = $glabel !== '' ? (float)($mat_by_group[$glabel] ?? 0) : 0.0;
        $c_extra = (float)$cat['alloc_tranche_1'] + (float)$cat['alloc_tranche_2'] + (float)$cat['alloc_tranche_3_realistic'];
    }
    $c_tot = $c_med + $c_food + $c_mat + $c_extra;
    $sum_med   += $c_med;
    $sum_food  += $c_food;
    $sum_mat   += $c_mat;
    $sum_extra += $c_extra;
    $cat_tot_by_code[$code] = $c_tot;
    $cat_rows[] = [
        'cat'   => $cat,
        'med'   => $c_med,
        'food'  => $c_food,
        'mat'   => $c_mat,
        'extra' => $c_extra,
        'tot'   => $c_tot,
    ];
}

$sum_grand = $sum_med + $sum_food + $sum_mat + $sum_extra;
$rem_grand = $grand_realistic - $sum_grand;

// ข้อมูลเปรียบเทียบกับปี 2569 (รับ-จ่ายจริง)
$fy69_income = [
    ['label' => '🟡 ก้อนที่ 1: งบสนับสนุนผู้บริหารฯ',     'y69' => 90000.00, 'y70' => $t1_realistic],
    ['label' => '🔵 ก้อนที่ 2: งบส่วนกลาง มหาวิทยาลัยพะเยา', 'y69' => 50000.00, 'y70' => $t2_realistic],
    ['label' => '🟣 ก้อนที่ 3: เงินสมทบรายหัว คณะ + กอง',    'y69' => 53100.00, 'y70' => $t3_realistic],
];
$fy69_income_total = 193100.00;

$fy69_expenses_compare = [
    [
        'group'    => '1. ฝ่ายขบวนพาเหรด + ฝ่ายกองเชียร์และสแตนเชียร์',
        'detail69' => 'เตรียมอุปกรณ์ชุดพาเหรด+สแตน (53,000) + ค่าเดินขบวน (17,786.75)',
        'y69'      => 70786.75,
        'y70'      => ($cat_tot_by_code['CAT_PARADE'] ?? 0) + ($cat_tot_by_code['CAT_CHEER'] ?? 0),
        'link'     => 'materials.php',
    ],
    [
        'group'    => '2. อุปกรณ์กีฬา / ค่าวัสดุการแข่งขัน (11 ชนิดกีฬา)',
        'detail69' => 'อุปกรณ์กีฬา แบดมินตัน (6,500)',
        'y69'      => 6500.00,
        'y70'      => $sport_sum_mat,
        'link'     => 'materials.php',
    ],
    [
        'group'    => '3. เวชภัณฑ์ปฐมพยาบาล + อาหารนักกีฬาและเครื่องดื่ม',
        'detail69' => 'เครื่องดื่ม+ปฐมพยาบาล (25,286) + อาหารรายวัน (15,950) + น้ำเดินขบวน (2,500) + อาหารว่างวันจริง (3,100.75)',
        'y69'      => 46836.75,
        'y70'      => $sport_sum_med + $sport_sum_food + ($cat_tot_by_code['CAT_MEDICAL'] ?? 0) + ($cat_tot_by_code['CAT_FOOD'] ?? 0),
        'link'     => 'food.php',
    ],
    [
        'group'    => '4. งบสำรองฉุกเฉิน (Contingency Buffer)',
        'detail69' => 'ปี 2569 ใช้ไม่เต็มวงเงิน เหลือเงินสดในมือ 18,976.50 ฿',
        'y69'      => 0.00,
        'y70'      => ($cat_tot_by_code['CAT_BUFFER'] ?? 0),
        'link'     => '',
    ],
];
$fy69_expense_total = 124123.50;

$fy69_expense_lines = [
    ['1. อาหารนักกีฬา (รายวัน)', 15950.00],
    ['2. อุปกรณ์กีฬา (แบดมินตัน)', 6500.00],
    ['3. เครื่องดื่ม + ชุดปฐมพยาบาล', 25286.00],
    ['4. เตรียมอุปกรณ์ชุดพาเหรด + สแตน', 53000.00],
    ['5. ค่าน้ำดื่ม (วันเดินขบวน)', 2500.00],
    ['6. ค่าเดินขบวน (ขบวนละ 2,000 บาท)', 17786.75],
    ['7. ค่าอาหารว่าง + เครื่องดื่ม (วันจริง)', 3100.75],
];

$page_title   = 'UP SPORT 2027 · รายงานภาพรวมงบประมาณ 3 ก้อน (GREEN TEAM)';
$page_crumb   = 'รายงานภาพรวมงบประมาณ 3 ก้อน';
$page_heading = 'รายงานบริหารงบประมาณ 3 ก้อน · ทัพสีเขียว';
$page_desc    = 'สรุปวงเงินงบประมาณ 3 ก้อน และยอดรวมคำขอใช้งบแบบเรียลไทม์จากระบบเวชภัณฑ์ อาหารและเครื่องดื่ม และค่าวัสดุ';
$page_icon    = '📊';

require_once __DIR__ . '/includes/header.php';
?>

<div class="kpi-grid">
  <div class="kpi-card gold">
    <div class="kpi-label">🟡 ก้อนที่ 1: งบสนับสนุนผู้บริหาร (งวดแรก)</div>
    <div class="kpi-val"><?= number_format($t1_realistic) ?> ฿</div>
    <div class="kpi-sub">รับเข้าแล้ว: <strong><?= number_format((float)$unit_sums['total_exec_received']) ?> ฿</strong> · ดูรายละเอียด <a href="units.php" style="text-decoration:underline;">งบ 9 ส่วนงาน</a></div>
  </div>

  <div class="kpi-card blue">
    <div class="kpi-label">🔵 ก้อนที่ 2: งบมหาวิทยาลัยพะเยา (ล็อกชื่อเบิก)</div>
    <div class="kpi-val"><?= number_format($t2_realistic) ?> ฿</div>
    <div class="kpi-sub">งบสนับสนุนส่วนกลาง มหาวิทยาลัยพะเยา</div>
  </div>

  <div class="kpi-card lime">
    <div class="kpi-label">🟣 ก้อนที่ 3: เงินรายหัว/โครงการคณะ (เต็ม 100%)</div>
    <div class="kpi-val"><?= number_format($t3_realistic) ?> ฿</div>
    <div class="kpi-sub">รับเข้าแล้ว: <strong><?= number_format((float)$unit_sums['total_headcount_received']) ?> ฿</strong> · พนักงาน <?= number_format((int)$unit_sums['total_staff']) ?> คน</div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">🟢 ยอดงบประมาณคงเหลือสุทธิ (รวม 3 ก้อน)</div>
    <div class="kpi-val" style="color:<?= $rem_grand < 0 ? '#dc2626' : 'var(--green-dark)' ?>;"><?= number_format($rem_grand) ?> ฿</div>
    <div class="kpi-sub">ตั้งต้น <strong><?= number_format($grand_realistic) ?> ฿</strong> − รวมขอใช้แล้ว <strong><?= number_format($sum_grand) ?> ฿</strong></div>
  </div>
</div>

<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div>
      <h2 style="font-size:1.2rem; font-weight:800;">รายงานสรุปงบประมาณประจำสีเขียว (รวมอัตโนมัติจากเวชภัณฑ์ + อาหาร/เครื่องดื่ม + ค่าวัสดุ)</h2>
      <p style="font-size:0.84rem; color:var(--muted);">ดึงยอดจริงแบบเรียลไทม์จากหน้า <a href="medical.php" style="text-decoration:underline; font-weight:700;">เวชภัณฑ์</a> · <a href="food.php" style="text-decoration:underline; font-weight:700;">อาหารและเครื่องดื่ม</a> · <a href="materials.php" style="text-decoration:underline; font-weight:700;">ค่าวัสดุ</a> (พร้อมงบจัดสรรเพิ่มเติมของฝ่ายกลาง)</p>
    </div>
    <?php if (is_admin_logged_in()): ?>
      <a href="admin.php?tab=budget" class="btn-primary btn-sm">⚙️ จัดสรรงบเพิ่มในหน้า Admin ›</a>
    <?php else: ?>
      <span class="status-pill">อัปเดตอัตโนมัติ Real-time</span>
    <?php endif; ?>
  </div>

  <div style="overflow-x:auto;">
    <table class="up-table">
      <thead>
        <tr>
          <th>ฝ่ายงาน / ชนิดกีฬา</th>
          <th>ผู้รับผิดชอบหลัก</th>
          <th>รายละเอียด</th>
          <th style="text-align:right;">🏥 เวชภัณฑ์</th>
          <th style="text-align:right;">🍱 อาหาร/ดื่ม</th>
          <th style="text-align:right;">📦 ค่าวัสดุ</th>
          <th style="text-align:right;">💼 งบจัดสรรเพิ่ม</th>
          <th style="text-align:right;">🟢 รวมงบประมาณ</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($cat_rows as $cr):
          $cat  = $cr['cat'];
          $cid  = (int)$cat['id'];
          $code = (string)($cat['category_code'] ?? '');
          $is_sports_cat = ($code === 'CAT_SPORTS');
          $is_buffer_cat = ($code === 'CAT_BUFFER');
          $cat_num = preg_match('/^(\d+)\./', (string)$cat['category_name'], $m) ? $m[1] : $cid;
        ?>
        <tr style="<?= $is_sports_cat ? 'background:#f0fdf4;' : ($is_buffer_cat ? 'background:#fefce8;' : '') ?>">
          <td><strong><?= h($cat['category_name']) ?></strong></td>
          <td>
            <strong><?= h($cat['lead_person']) ?></strong>
            <div style="font-size:0.78rem; color:var(--muted);"><?= h($cat['responsible_unit']) ?></div>
          </td>
          <td style="font-size:0.84rem; color:var(--muted);">
            <?= h($cat['notes']) ?>
            <?php if ($code === 'CAT_MEDICAL' && $sport_sum_med > 0): ?>
              <div style="font-size:0.75rem; color:#047857;">* ยอดเวชภัณฑ์รายกีฬา (<?= number_format($sport_sum_med) ?> ฿) รวมอยู่ในข้อ 3 แล้ว</div>
            <?php elseif ($code === 'CAT_FOOD' && $sport_sum_food > 0): ?>
              <div style="font-size:0.75rem; color:#047857;">* ยอดอาหาร/เครื่องดื่มรายกีฬา (<?= number_format($sport_sum_food) ?> ฿) รวมอยู่ในข้อ 3 แล้ว</div>
            <?php endif; ?>
          </td>
          <td style="text-align:right; font-weight:750; color:#047857;"><?= $cr['med'] > 0 ? number_format($cr['med']) . ' ฿' : '-' ?></td>
          <td style="text-align:right; font-weight:750; color:#0284c7;"><?= $cr['food'] > 0 ? number_format($cr['food']) . ' ฿' : '-' ?></td>
          <td style="text-align:right; font-weight:750; color:#b45309;"><?= $cr['mat'] > 0 ? number_format($cr['mat']) . ' ฿' : '-' ?></td>
          <td style="text-align:right; font-weight:750; color:#6d28d9;"><?= $cr['extra'] > 0 ? number_format($cr['extra']) . ' ฿' : '-' ?></td>
          <td style="text-align:right; font-weight:850; color:var(--green-dark);"><?= number_format($cr['tot']) ?> ฿</td>
        </tr>

        <?php if ($is_sports_cat): ?>
          <!-- แสดงรายการย่อยครบทั้ง 11 ชนิดกีฬา (ดึงจากเวชภัณฑ์ + อาหาร/ดื่ม + ค่าวัสดุ) -->
          <?php foreach ($sports as $sp):
            $sid  = (int)$sp['id'];
            $sno  = (int)$sp['sport_no'];
            $sm   = (float)($med_by_sport[$sid] ?? 0);
            $sf   = (float)($food_by_sport[$sid] ?? 0);
            $smat = (float)($mat_by_sport[$sid] ?? 0);
            $stot = $sm + $sf + $smat;
          ?>
          <tr style="background:#fafdfb; font-size:0.84rem;">
            <td style="padding-left:32px; color:var(--green-dark);">
              <strong><?= h($cat_num) ?>.<?= $sno ?> <?= h($sp['sport_name']) ?></strong>
              <span style="color:var(--muted);"> (<?= h($sp['sport_type']) ?>)</span>
            </td>
            <td>
              <?= h($sp['manager_name']) ?><?= $sp['sub_manager_name'] ? ' / ' . h($sp['sub_manager_name']) : '' ?>
              <span style="font-size:0.75rem; color:var(--muted);"> (<?= h($sp['manager_unit']) ?>)</span>
            </td>
            <td style="color:var(--muted); font-size:0.8rem;">สนาม: <?= h($sp['default_venue']) ?></td>
            <td style="text-align:right; color:<?= $sm > 0 ? '#047857' : 'var(--muted)' ?>;">
              <?php if ($sm > 0): ?><a href="medical.php?sport_id=<?= $sid ?>" style="color:#047857; text-decoration:underline;"><?= number_format($sm) ?> ฿</a><?php else: ?>-<?php endif; ?>
            </td>
            <td style="text-align:right; color:<?= $sf > 0 ? '#0284c7' : 'var(--muted)' ?>;">
              <?php if ($sf > 0): ?><a href="food.php?sport_id=<?= $sid ?>" style="color:#0284c7; text-decoration:underline;"><?= number_format($sf) ?> ฿</a><?php else: ?>-<?php endif; ?>
            </td>
            <td style="text-align:right; color:<?= $smat > 0 ? '#b45309' : 'var(--muted)' ?>;">
              <?php if ($smat > 0): ?><a href="materials.php?group=<?= urlencode('sport:' . $sid) ?>" style="color:#b45309; text-decoration:underline;"><?= number_format($smat) ?> ฿</a><?php else: ?>-<?php endif; ?>
            </td>
            <td style="text-align:right; color:var(--muted);">-</td>
            <td style="text-align:right; font-weight:750; color:var(--green-dark);"><?= $stot > 0 ? number_format($stot) . ' ฿' : '-' ?></td>
          </tr>
          <?php endforeach; ?>
        <?php endif; ?>

        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr style="background:#f0fdf4; font-weight:800; color:var(--ink);">
          <td colspan="3" style="text-align:right;">รวมงบประมาณที่ขอใช้ / จัดสรรแล้วทั้งหมด</td>
          <td style="text-align:right; color:#047857;"><?= number_format($sum_med) ?> ฿</td>
          <td style="text-align:right; color:#0284c7;"><?= number_format($sum_food) ?> ฿</td>
          <td style="text-align:right; color:#b45309;"><?= number_format($sum_mat) ?> ฿</td>
          <td style="text-align:right; color:#6d28d9;"><?= number_format($sum_extra) ?> ฿</td>
          <td style="text-align:right; font-size:1.05rem;"><?= number_format($sum_grand) ?> ฿</td>
        </tr>
        <tr style="background:#f8fafc; font-weight:750; color:var(--muted);">
          <td colspan="7" style="text-align:right;">วงเงินงบประมาณตั้งต้นทั้ง 3 ก้อน (ก้อน 1: <?= number_format($t1_realistic) ?> + ก้อน 2: <?= number_format($t2_realistic) ?> + ก้อน 3: <?= number_format($t3_realistic) ?>)</td>
          <td style="text-align:right;"><?= number_format($grand_realistic) ?> ฿</td>
        </tr>
        <tr style="background:#dcfce7; font-weight:900; color:var(--green-dark); border-top:2px solid var(--green);">
          <td colspan="7" style="text-align:right; font-size:1.02rem;">🟢 ยอดงบประมาณคงเหลือสุทธิ (ตั้งต้น − รวมงบประมาณ)</td>
          <td style="text-align:right; font-size:1.12rem; color:<?= $rem_grand < 0 ? '#dc2626' : '#065f46' ?>;"><?= number_format($rem_grand) ?> ฿</td>
        </tr>
      </tfoot>
    </table>
  </div>
</div>

<!-- ตารางเปรียบเทียบงบประมาณ ปี 2569 (รับ-จ่ายจริง) เทียบกับ ปี 2570 (ปัจจุบัน) -->
<div class="white-shell" style="margin-top:22px;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div>
      <h2 style="font-size:1.2rem; font-weight:800;">📈 ตารางเปรียบเทียบงบประมาณทัพสีเขียว: ปี 2569 (รับ–จ่ายจริง) เทียบกับ ปี 2570</h2>
      <p style="font-size:0.84rem; color:var(--muted);">เปรียบเทียบรายรับและยอดใช้จ่ายจริงปี 2569 กับข้อมูลจริงจากระบบปี 2570 แบบเรียลไทม์</p>
    </div>
    <span class="status-pill info">อ้างอิงปี 2569: จ่ายจริง 124,123.50 ฿ (64.3%)</span>
  </div>

  <!-- 1. เทียบรายรับ -->
  <h3 style="font-size:0.98rem; font-weight:800; color:var(--green-dark); margin:0 0 8px;">1) เปรียบเทียบแหล่งรายรับ (ปี 2569 vs ปี 2570)</h3>
  <div style="overflow-x:auto; margin-bottom:20px;">
    <table class="up-table">
      <thead>
        <tr>
          <th>แหล่งงบประมาณ</th>
          <th style="text-align:right;">ปี 2569 (รับจริง)</th>
          <th style="text-align:right;">ปี 2570 (แผนตั้งต้น)</th>
          <th style="text-align:right;">ส่วนต่าง (2570 − 2569)</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($fy69_income as $inc):
          $diff = $inc['y70'] - $inc['y69'];
        ?>
        <tr>
          <td><strong><?= h($inc['label']) ?></strong></td>
          <td style="text-align:right;"><?= number_format($inc['y69']) ?> ฿</td>
          <td style="text-align:right; font-weight:750; color:var(--green-dark);"><?= number_format($inc['y70']) ?> ฿</td>
          <td style="text-align:right; font-weight:750; color:<?= $diff < 0 ? '#b45309' : '#065f46' ?>;">
            <?= ($diff > 0 ? '+' : '') . number_format($diff) ?> ฿
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <?php $inc_diff_tot = $grand_realistic - $fy69_income_total; ?>
        <tr style="background:#f0fdf4; font-weight:850; color:var(--green-dark);">
          <td style="text-align:right;">รวมรายรับทั้งหมด</td>
          <td style="text-align:right;"><?= number_format($fy69_income_total) ?> ฿</td>
          <td style="text-align:right;"><?= number_format($grand_realistic) ?> ฿</td>
          <td style="text-align:right; color:<?= $inc_diff_tot < 0 ? '#b45309' : '#065f46' ?>;">
            <?= ($inc_diff_tot > 0 ? '+' : '') . number_format($inc_diff_tot) ?> ฿
          </td>
        </tr>
      </tfoot>
    </table>
    <div style="font-size:0.78rem; color:var(--muted); margin-top:6px;">
      หมายเหตุปี 2569: รับรวม 193,100 ฿ (ส่วนกลาง 50,000 + คณะ/กอง 53,100 + ผู้บริหาร 90,000) · จ่ายจริง 124,123.50 ฿ · คงเหลือสุทธิ 68,976.50 ฿ (เงินสดในมือ 18,976.50 ฿)
    </div>
  </div>

  <!-- 2. เทียบรายจ่าย -->
  <h3 style="font-size:0.98rem; font-weight:800; color:var(--green-dark); margin:0 0 8px;">2) เปรียบเทียบค่าใช้จ่ายแยกหมวด (ปี 2569 จ่ายจริง vs ปี 2570 ปัจจุบัน)</h3>
  <div style="overflow-x:auto;">
    <table class="up-table">
      <thead>
        <tr>
          <th>หมวดค่าใช้จ่าย</th>
          <th style="text-align:right;">ปี 2569 (จ่ายจริง)</th>
          <th style="text-align:center;">สัดส่วนปี 69</th>
          <th style="text-align:right;">ปี 2570 (รวมยอดปัจจุบัน)</th>
          <th style="text-align:right;">ส่วนต่าง (2570 − 2569)</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($fy69_expenses_compare as $row):
          $pct69 = $fy69_expense_total > 0 ? ($row['y69'] / $fy69_expense_total) * 100 : 0;
          $diff_y = $row['y70'] - $row['y69'];
        ?>
        <tr>
          <td>
            <strong><?= h($row['group']) ?></strong>
            <div style="font-size:0.77rem; color:var(--muted);">ปี 69: <?= h($row['detail69']) ?></div>
          </td>
          <td style="text-align:right; font-weight:750;">
            <?= $row['y69'] > 0 ? number_format($row['y69'], 2) . ' ฿' : '-' ?>
          </td>
          <td style="text-align:center; color:var(--muted); font-size:0.82rem;">
            <?= $row['y69'] > 0 ? number_format($pct69, 1) . '%' : '-' ?>
          </td>
          <td style="text-align:right; font-weight:800; color:var(--green-dark);">
            <?php if ($row['y70'] > 0): ?>
              <?php if ($row['link']): ?>
                <a href="<?= h($row['link']) ?>" style="color:var(--green-dark); text-decoration:underline;"><?= number_format($row['y70']) ?> ฿</a>
              <?php else: ?>
                <?= number_format($row['y70']) ?> ฿
              <?php endif; ?>
            <?php else: ?>
              -
            <?php endif; ?>
          </td>
          <td style="text-align:right; font-weight:750; color:<?= $diff_y > 0 ? '#dc2626' : '#065f46' ?>;">
            <?= ($diff_y > 0 ? '+' : '') . number_format($diff_y, 2) ?> ฿
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <?php $diff_tot = $sum_grand - $fy69_expense_total; ?>
        <tr style="background:#dcfce7; font-weight:850; color:var(--green-dark);">
          <td style="text-align:right;">รวมค่าใช้จ่ายทั้งหมด</td>
          <td style="text-align:right;"><?= number_format($fy69_expense_total, 2) ?> ฿</td>
          <td style="text-align:center;">100%</td>
          <td style="text-align:right;"><?= number_format($sum_grand) ?> ฿</td>
          <td style="text-align:right; color:<?= $diff_tot > 0 ? '#dc2626' : '#065f46' ?>;">
            <?= ($diff_tot > 0 ? '+' : '') . number_format($diff_tot, 2) ?> ฿
          </td>
        </tr>
      </tfoot>
    </table>
  </div>

  <!-- รายละเอียดรายจ่ายจริง 7 รายการ ปี 2569 (พับเก็บได้) -->
  <details style="margin-top:14px; background:#f8fcf9; border:1px solid var(--line); border-radius:12px; padding:10px 14px;">
    <summary style="cursor:pointer; font-weight:800; color:var(--green-dark); font-size:0.88rem;">
      📋 ดูรายละเอียดรายการจ่ายจริงทั้ง 7 รายการของปี 2569 (รวม 124,123.50 ฿)
    </summary>
    <div style="overflow-x:auto; margin-top:10px;">
      <table class="up-table" style="font-size:0.84rem;">
        <thead>
          <tr>
            <th>รายการจ่ายจริง ปี 2569</th>
            <th style="text-align:right;">จำนวนเงิน (฿)</th>
            <th style="text-align:right;">สัดส่วน (%)</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($fy69_expense_lines as $ln): ?>
          <tr>
            <td><?= h($ln[0]) ?></td>
            <td style="text-align:right; font-weight:700;"><?= number_format($ln[1], 2) ?> ฿</td>
            <td style="text-align:right; color:var(--muted);"><?= number_format(($ln[1] / $fy69_expense_total) * 100, 1) ?>%</td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background:#ecfdf5; font-weight:850; color:var(--green-dark);">
            <td style="text-align:right;">รวมจ่ายจริงปี 2569</td>
            <td style="text-align:right;"><?= number_format($fy69_expense_total, 2) ?> ฿</td>
            <td style="text-align:right;">100.0%</td>
          </tr>
        </tfoot>
      </table>
    </div>
  </details>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
