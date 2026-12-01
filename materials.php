<?php
require_once __DIR__ . '/config/auth.php';

$reg_passcode = trim((string)(getenv('REG_PASSCODE') !== false ? getenv('REG_PASSCODE') : 'GREEN70'));

// IP-based rate limiter (ponytail: single-server temp-file limiter; upgrade to Redis if scaled across nodes)
function _mat_reg_rate_file(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'green_sport_mat_' . hash('sha256', $ip) . '.json';
}

function mat_reg_rate_check_and_hit(bool $record_hit = false): bool {
    $file = _mat_reg_rate_file();
    $now = time();
    $window = 600; // 10 minutes
    $max_attempts = 25;
    $attempts = [];

    if (file_exists($file)) {
        $data = json_decode((string)@file_get_contents($file), true);
        if (is_array($data)) {
            $attempts = array_values(array_filter($data, function ($t) use ($now, $window) {
                return is_int($t) && ($now - $t) < $window;
            }));
        }
    }
    if (count($attempts) >= $max_attempts) {
        return true;
    }
    if ($record_hit) {
        $attempts[] = $now;
        @file_put_contents($file, json_encode($attempts), LOCK_EX);
    }
    return false;
}

$extra_groups = [
    'ฝ่ายขบวนพาเหรด',
    'ฝ่ายกองเชียร์และสแตนเชียร์',
    'ฝ่ายอาหาร เครื่องดื่ม และซุ้มสวัสดิการ',
    'ฝ่ายปฐมพยาบาล และยา',
    'ส่วนกลางทัพสีเขียว',
];

$sports = $pdo->query("SELECT * FROM sports ORDER BY sport_no ASC")->fetchAll();
$sport_by_id = [];
foreach ($sports as $sp) {
    $sport_by_id[(int)$sp['id']] = $sp;
}

$mat_error = '';
$mat_ok    = '';
if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $mat_ok = 'บันทึกรายการขอจัดซื้อค่าวัสดุ / อุปกรณ์เรียบร้อยแล้ว!';
}

$filter_key = trim((string)($_GET['group'] ?? ''));

// ============================================================================
// HANDLE PUBLIC / SPORT MANAGER MATERIAL REQUEST POST
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_public_material') {
    $is_admin_post = is_admin_logged_in();

    if (!verify_csrf()) {
        $mat_error = 'คำขอไม่ถูกต้อง (CSRF Token หมดอายุ) กรุณารีเฟรชหน้าแล้วลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && trim((string)($_POST['website_url'] ?? '')) !== '') {
        mat_reg_rate_check_and_hit(true);
        usleep(300000);
        $mat_error = 'ไม่สามารถทำรายการได้ กรุณาลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && mat_reg_rate_check_and_hit(false)) {
        $mat_error = 'ส่งข้อมูลถี่เกินกำหนด กรุณารอสักครู่ (ประมาณ 10 นาที) แล้วลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && $reg_passcode !== '' && !hash_equals(strtoupper($reg_passcode), strtoupper(trim((string)($_POST['reg_passcode'] ?? ''))))) {
        mat_reg_rate_check_and_hit(true);
        usleep(300000);
        $mat_error = 'รหัสลงทะเบียนสีเขียวไม่ถูกต้อง กรุณาสอบถามรหัสจากกลุ่ม LINE หรือผู้ประสานงานสีเขียว';
    } else {
        $target_raw = trim((string)($_POST['target_group'] ?? ''));
        $sport_id   = null;
        $group_lbl  = null;

        if (strpos($target_raw, 'sport:') === 0) {
            $sid = (int)substr($target_raw, 6);
            if (isset($sport_by_id[$sid])) {
                $sport_id = $sid;
            }
        } elseif (strpos($target_raw, 'group:') === 0) {
            $gl = substr($target_raw, 6);
            if (in_array($gl, $extra_groups, true)) {
                $group_lbl = $gl;
            }
        }

        $item_name = mb_substr(trim((string)($_POST['item_name'] ?? '')), 0, 180);
        $spec      = mb_substr(trim((string)($_POST['spec_or_brand'] ?? '')), 0, 180);
        $unit_name = mb_substr(trim((string)($_POST['unit_name'] ?? 'ชิ้น')), 0, 50);
        if ($unit_name === '') {
            $unit_name = 'ชิ้น';
        }
        $qty        = max(1, min(10000, (int)($_POST['qty'] ?? 1)));
        $unit_price = max(0.0, min(500000.0, (float)($_POST['unit_price'] ?? 0)));
        $requester  = mb_substr(trim((string)($_POST['requester_name'] ?? '')), 0, 120);
        $notes      = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 255);

        if ($sport_id === null && $group_lbl === null) {
            $mat_error = 'กรุณาเลือกชนิดกีฬาหรือฝ่ายงานที่ต้องการขอเบิกค่าวัสดุ';
        } elseif ($item_name === '') {
            $mat_error = 'กรุณาระบุชื่อรายการวัสดุ / อุปกรณ์';
        } else {
            $ins = $pdo->prepare("
                INSERT INTO material_requests (sport_id, group_label, item_name, spec_or_brand, unit_name, qty, unit_price, requester_name, notes)
                VALUES (:sport_id, :group_label, :item_name, :spec, :unit_name, :qty, :unit_price, :requester, :notes)
            ");
            $ins->execute([
                ':sport_id'    => $sport_id,
                ':group_label' => $group_lbl,
                ':item_name'   => $item_name,
                ':spec'        => $spec !== '' ? $spec : null,
                ':unit_name'   => $unit_name,
                ':qty'         => $qty,
                ':unit_price'  => $unit_price,
                ':requester'   => $requester !== '' ? $requester : null,
                ':notes'       => $notes !== '' ? $notes : null,
            ]);
            if (!$is_admin_post) {
                mat_reg_rate_check_and_hit(true);
            }
            $redir_grp = urlencode($target_raw);
            header("Location: materials.php?group={$redir_grp}&saved=1");
            exit;
        }
    }
}

// ดึงรายการค่าวัสดุทั้งหมด
$all_rows = $pdo->query("
    SELECT mr.*, s.sport_no, s.sport_name, s.manager_name
    FROM material_requests mr
    LEFT JOIN sports s ON s.id = mr.sport_id
    ORDER BY COALESCE(s.sport_no, 99) ASC, mr.group_label ASC, mr.id ASC
")->fetchAll();

// สรุปยอดรวมแยกตามกีฬา/ฝ่าย
$summary_by_group = [];
$grand_mat_total  = 0.0;
$grand_item_count = count($all_rows);

foreach ($all_rows as $r) {
    $gkey = $r['sport_id'] ? ('sport:' . (int)$r['sport_id']) : ('group:' . (string)$r['group_label']);
    $gtitle = $r['sport_id']
        ? ((int)$r['sport_no'] . '. ' . $r['sport_name'])
        : (string)($r['group_label'] ?: 'ส่วนกลางทัพสีเขียว');
    $line_tot = (int)$r['qty'] * (float)$r['unit_price'];
    $grand_mat_total += $line_tot;

    if (!isset($summary_by_group[$gkey])) {
        $summary_by_group[$gkey] = [
            'key'     => $gkey,
            'title'   => $gtitle,
            'manager' => $r['sport_id'] ? (string)$r['manager_name'] : '',
            'count'   => 0,
            'total'   => 0.0,
            'items'   => [],
        ];
    }
    $summary_by_group[$gkey]['count']++;
    $summary_by_group[$gkey]['total'] += $line_tot;
    $summary_by_group[$gkey]['items'][] = $r;
}

$visible_groups = $summary_by_group;
if ($filter_key !== '' && isset($summary_by_group[$filter_key])) {
    $visible_groups = [$filter_key => $summary_by_group[$filter_key]];
} elseif ($filter_key !== '') {
    $visible_groups = [];
}

$page_title   = 'UP SPORT 2027 · รายงานและสำรวจค่าวัสดุ/อุปกรณ์';
$page_crumb   = 'รายงานค่าวัสดุและอุปกรณ์';
$page_heading = 'สำรวจและรายงานค่าวัสดุ / อุปกรณ์ทัพสีเขียว';
$page_desc    = 'เปิดให้ผู้จัดการกีฬาทั้ง 11 ชนิด และฝ่ายงานต่าง ๆ แจ้งรายการขอจัดซื้อวัสดุ อุปกรณ์แข่งขัน พร็อพ และค่าใช้จ่ายประกอบกิจกรรม';
$page_icon    = '📦';

require_once __DIR__ . '/includes/header.php';
?>

<?php if ($mat_ok): ?>
  <div class="flash-ok" style="margin-bottom:16px;">✅ <?= h($mat_ok) ?></div>
<?php endif; ?>
<?php if ($mat_error): ?>
  <div style="background:#fee2e2; border:1px solid #fca5a5; color:#991b1b; padding:10px 14px; border-radius:10px; font-weight:700; margin-bottom:16px; font-size:0.88rem;">
    ⚠️ <?= h($mat_error) ?>
  </div>
<?php endif; ?>

<!-- KPI สรุปค่าวัสดุ -->
<div class="kpi-grid">
  <div class="kpi-card gold">
    <div class="kpi-label">📦 จำนวนรายการวัสดุที่แจ้งทั้งหมด</div>
    <div class="kpi-val"><?= number_format($grand_item_count) ?> รายการ</div>
    <div class="kpi-sub">จาก <strong><?= count($summary_by_group) ?></strong> ชนิดกีฬา / ฝ่ายงาน</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">🟢 รวมงบประมาณค่าวัสดุทั้งสิ้น</div>
    <div class="kpi-val"><?= number_format($grand_mat_total) ?> ฿</div>
    <div class="kpi-sub">คำนวณอัตโนมัติจากจำนวน × ราคาต่อหน่วย</div>
  </div>
</div>

<!-- ฟอร์มเพิ่มรายการค่าวัสดุ -->
<div id="matFormBox" class="white-shell" style="display:<?= $mat_error ? 'block' : 'none' ?>; border:2px solid var(--green); background:#f8fdf9;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
    <div>
      <h2 style="font-size:1.15rem; font-weight:850; color:var(--green-dark); margin:0;">➕ แจ้งรายการขอจัดซื้อค่าวัสดุ / อุปกรณ์</h2>
      <p style="font-size:0.82rem; color:var(--muted); margin-top:2px;">เลือกชนิดกีฬาหรือฝ่ายงาน แล้วกรอกชื่อรายการ จำนวน และราคาประมาณการต่อหน่วย</p>
    </div>
    <button type="button" class="btn-sm" style="background:#e2e8f0; color:#0f172a; border:none; cursor:pointer;" onclick="toggleMatForm()">✕ ปิดฟอร์ม</button>
  </div>

  <?php $sel_target = (string)($_POST['target_group'] ?? $filter_key); ?>
  <form method="post" class="form-grid" style="margin-bottom:0;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_public_material" />
    <div style="position:absolute; left:-9999px; opacity:0; height:0; width:0; overflow:hidden;" aria-hidden="true">
      <label>Website</label>
      <input type="text" name="website_url" value="" tabindex="-1" autocomplete="off" />
    </div>

    <div class="form-group">
      <label>ชนิดกีฬา / ฝ่ายงาน *</label>
      <select name="target_group" class="form-control" required>
        <option value="">-- เลือกชนิดกีฬา / ฝ่ายงาน --</option>
        <optgroup label="11 ชนิดกีฬา">
          <?php foreach ($sports as $sp): $val = 'sport:' . (int)$sp['id']; ?>
            <option value="<?= h($val) ?>" <?= $sel_target === $val ? 'selected' : '' ?>>
              <?= (int)$sp['sport_no'] ?>. <?= h($sp['sport_name']) ?>
            </option>
          <?php endforeach; ?>
        </optgroup>
        <optgroup label="ฝ่ายงานกลางทัพสีเขียว">
          <?php foreach ($extra_groups as $eg): $val = 'group:' . $eg; ?>
            <option value="<?= h($val) ?>" <?= $sel_target === $val ? 'selected' : '' ?>>
              <?= h($eg) ?>
            </option>
          <?php endforeach; ?>
        </optgroup>
      </select>
    </div>

    <div class="form-group">
      <label>ชื่อรายการวัสดุ / อุปกรณ์ *</label>
      <input type="text" name="item_name" value="<?= h($_POST['item_name'] ?? '') ?>" placeholder="เช่น ลูกแบดมินตัน, พร็อพพาเหรด, ค่ากองกลาง" class="form-control" maxlength="180" required />
    </div>

    <div class="form-group">
      <label>ยี่ห้อ / รุ่น / สเปก (ถ้ามี)</label>
      <input type="text" name="spec_or_brand" value="<?= h($_POST['spec_or_brand'] ?? '') ?>" placeholder="เช่น Victor No.1 สีเขียว, ขนาด 4 นิ้ว" class="form-control" maxlength="180" />
    </div>

    <div class="form-group">
      <label>หน่วยนับ *</label>
      <input type="text" name="unit_name" value="<?= h($_POST['unit_name'] ?? 'ชิ้น') ?>" placeholder="เช่น ลูก, อัน, ชุด, กล่อง, ครั้ง" class="form-control" maxlength="50" required />
    </div>

    <div class="form-group">
      <label>จำนวน *</label>
      <input type="number" id="mat_qty" name="qty" min="1" max="10000" value="<?= (int)($_POST['qty'] ?? 1) ?>" class="form-control" oninput="recalcMatLine()" required />
    </div>

    <div class="form-group">
      <label>ราคาต่อหน่วย (฿) *</label>
      <input type="number" id="mat_price" name="unit_price" min="0" step="0.5" value="<?= h($_POST['unit_price'] ?? '0') ?>" class="form-control" oninput="recalcMatLine()" required />
    </div>

    <div class="form-group">
      <label>รวมเป็นเงิน (คำนวณอัตโนมัติ)</label>
      <div id="mat_line_preview" style="padding:7px 12px; border-radius:8px; background:#dcfce7; border:1px solid #86efac; color:#064e3b; font-weight:850;">0 ฿</div>
    </div>

    <div class="form-group">
      <label>ชื่อผู้แจ้งรายการ</label>
      <input type="text" name="requester_name" value="<?= h($_POST['requester_name'] ?? '') ?>" placeholder="เช่น อ.โอน / พี่แอน" class="form-control" maxlength="120" />
    </div>

    <div class="form-group">
      <label>หมายเหตุ (ถ้ามี)</label>
      <input type="text" name="notes" value="<?= h($_POST['notes'] ?? '') ?>" placeholder="รายละเอียดเพิ่มเติม" class="form-control" maxlength="255" />
    </div>

    <?php if (!is_admin_logged_in() && $reg_passcode !== ''): ?>
    <div class="form-group">
      <label>🔑 รหัสลงทะเบียนสีเขียว *</label>
      <input type="text" name="reg_passcode" placeholder="สอบถามจากกลุ่ม LINE สีเขียว" autocomplete="off" class="form-control" required />
    </div>
    <?php endif; ?>

    <div class="form-group" style="display:flex; align-items:flex-end;">
      <button type="submit" class="btn-primary" style="width:100%;">💾 บันทึกรายการค่าวัสดุ</button>
    </div>
  </form>
</div>

<!-- ส่วนที่ 1: สรุปงบค่าวัสดุแยกตามกีฬา/ฝ่าย -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <h2 style="font-size:1.2rem; font-weight:800;">1. สรุปยอดค่าวัสดุแยกตามชนิดกีฬา / ฝ่ายงาน</h2>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
      <button type="button" class="btn-primary btn-sm" onclick="toggleMatForm(true)">➕ แจ้งรายการค่าวัสดุใหม่</button>
      <?php if (is_admin_logged_in()): ?>
        <a href="admin.php?tab=materials" class="btn-primary btn-sm" style="background:#0f766e;">⚙️ จัดการ/ลบในหน้า Admin ›</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if (empty($summary_by_group)): ?>
    <div style="text-align:center; padding:24px; background:#f8fcf9; border-radius:12px; border:1px dashed var(--line); color:var(--muted);">
      ยังไม่มีรายการขอจัดซื้อค่าวัสดุในระบบ — กดปุ่ม <strong>➕ แจ้งรายการค่าวัสดุใหม่</strong> ด้านบนเพื่อเริ่มกรอกได้เลย
    </div>
  <?php else: ?>
    <div style="overflow-x:auto;">
      <table class="up-table">
        <thead>
          <tr>
            <th>ชนิดกีฬา / ฝ่ายงาน</th>
            <th style="text-align:center;">จำนวนรายการ</th>
            <th style="text-align:right;">รวมงบค่าวัสดุ (฿)</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($summary_by_group as $g): ?>
          <tr>
            <td>
              <a href="materials.php?group=<?= urlencode($g['key']) ?>" style="font-weight:800; color:var(--green-dark);">
                <?= h($g['title']) ?>
              </a>
              <?php if ($g['manager']): ?>
                <span style="font-size:0.78rem; color:var(--muted);"> (ผจก.ทีม: <?= h($g['manager']) ?>)</span>
              <?php endif; ?>
            </td>
            <td style="text-align:center;"><span class="status-pill info"><?= (int)$g['count'] ?> รายการ</span></td>
            <td style="text-align:right; font-weight:850; color:var(--green-dark);"><?= number_format($g['total']) ?> ฿</td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background:#dcfce7; font-weight:850; color:var(--green-dark);">
            <td colspan="2" style="text-align:right;">รวมงบค่าวัสดุทั้งสิ้น (<?= number_format($grand_item_count) ?> รายการ)</td>
            <td style="text-align:right; font-size:1.05rem;"><?= number_format($grand_mat_total) ?> ฿</td>
          </tr>
        </tfoot>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- ส่วนที่ 2: รายละเอียดรายการวัสดุทั้งหมด -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div>
      <h2 style="font-size:1.2rem; font-weight:800;">2. รายละเอียดรายการขอจัดซื้อค่าวัสดุ / อุปกรณ์</h2>
      <p style="font-size:0.84rem; color:var(--muted);">แยกตามชนิดกีฬาและฝ่ายงาน</p>
    </div>

    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
      <form method="get" style="display:flex; align-items:center; gap:8px; margin:0;">
        <label style="font-size:0.84rem; font-weight:700; color:var(--muted);">กรองตามกีฬา/ฝ่าย:</label>
        <select name="group" class="form-control" style="width:auto; padding:5px 10px;" onchange="this.form.submit()">
          <option value="">-- แสดงทุกกีฬาและฝ่ายงาน --</option>
          <?php foreach ($summary_by_group as $gk => $g): ?>
            <option value="<?= h($gk) ?>" <?= $filter_key === $gk ? 'selected' : '' ?>>
              <?= h($g['title']) ?> (<?= (int)$g['count'] ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>
  </div>

  <?php if (empty($visible_groups)): ?>
    <div style="text-align:center; padding:24px; background:#f8fcf9; border-radius:12px; border:1px dashed var(--line); color:var(--muted);">
      ไม่พบรายการค่าวัสดุในหมวดที่เลือก
    </div>
  <?php else: ?>
    <?php foreach ($visible_groups as $g): ?>
      <div class="date-bar">
        <span>📦 <?= h($g['title']) ?><?= $g['manager'] ? ' (ผู้จัดการทีม: ' . h($g['manager']) . ')' : '' ?></span>
        <span style="font-size:0.8rem; color:#a7f3d0;"><?= (int)$g['count'] ?> รายการ · รวม <?= number_format($g['total']) ?> ฿</span>
      </div>
      <div style="overflow-x:auto; margin-bottom:16px;">
        <table class="up-table">
          <thead>
            <tr>
              <th>ที่</th>
              <th>รายการวัสดุ / อุปกรณ์</th>
              <th>ยี่ห้อ / รายละเอียด</th>
              <th style="text-align:center;">จำนวน</th>
              <th>หน่วยนับ</th>
              <th style="text-align:right;">ราคา/หน่วย</th>
              <th style="text-align:right;">รวมเป็นเงิน</th>
              <th>ผู้แจ้ง / หมายเหตุ</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($g['items'] as $idx => $it):
              $q = (int)$it['qty'];
              $pr = (float)$it['unit_price'];
              $sub = $q * $pr;
            ?>
            <tr>
              <td><?= $idx + 1 ?></td>
              <td><strong><?= h($it['item_name']) ?></strong></td>
              <td style="color:var(--muted); font-size:0.84rem;"><?= h($it['spec_or_brand'] ?: '-') ?></td>
              <td style="text-align:center; font-weight:800; color:var(--green-dark);"><?= number_format($q) ?></td>
              <td><?= h($it['unit_name']) ?></td>
              <td style="text-align:right;"><?= fmod($pr, 1) > 0 ? number_format($pr, 2) : number_format($pr) ?> ฿</td>
              <td style="text-align:right; font-weight:800; color:var(--green-dark);"><?= fmod($sub, 1) > 0 ? number_format($sub, 2) : number_format($sub) ?> ฿</td>
              <td style="font-size:0.8rem; color:var(--muted);">
                <?= h($it['requester_name'] ?: '-') ?>
                <?php if (!empty($it['notes'])): ?>
                  <div><?= h($it['notes']) ?></div>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background:#f0fdf4; font-weight:800; color:var(--green-dark);">
              <td colspan="6" style="text-align:right;">รวมงบค่าวัสดุ <?= h($g['title']) ?></td>
              <td style="text-align:right;"><?= number_format($g['total']) ?> ฿</td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<script>
  function toggleMatForm(forceOpen) {
    var box = document.getElementById('matFormBox');
    if (!box) return;
    var show = forceOpen === true ? true : (box.style.display === 'none' || box.style.display === '');
    box.style.display = show ? 'block' : 'none';
    if (show) {
      recalcMatLine();
      box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }
  function recalcMatLine() {
    var q = Math.max(0, parseInt(document.getElementById('mat_qty').value, 10) || 0);
    var p = Math.max(0, parseFloat(document.getElementById('mat_price').value) || 0);
    var tot = q * p;
    var el = document.getElementById('mat_line_preview');
    if (el) el.textContent = tot.toLocaleString('en-US') + ' ฿';
  }
  recalcMatLine();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
