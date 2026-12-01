<?php
require_once __DIR__ . '/config/auth.php';

// ซ่อนรายการเครื่องดื่ม M21-M24 ชั่วคราวในหน้ารายงานเวชภัณฑ์ (ข้อมูลใน DB ยังคงอยู่ครบ)
$hidden_drink_codes = "'M21','M22','M23','M24'";
$reg_passcode = trim((string)(getenv('REG_PASSCODE') !== false ? getenv('REG_PASSCODE') : 'GREEN70'));

// IP-based rate limiter (ponytail: single-server temp-file limiter; upgrade to Redis if scaled across nodes)
function _med_reg_rate_file(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'green_sport_med_' . hash('sha256', $ip) . '.json';
}

function med_reg_rate_check_and_hit(bool $record_hit = false): bool {
    $file = _med_reg_rate_file();
    $now = time();
    $window = 600; // 10 minutes
    $max_attempts = 20;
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

$med_error = '';
$med_ok    = '';
if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $med_ok = 'บันทึกความต้องการเวชภัณฑ์และอัปเดตยอดรวมคลังกลางเรียบร้อยแล้ว!';
}

$med_items = $pdo->query("SELECT * FROM medical_items WHERE item_code NOT IN ({$hidden_drink_codes}) ORDER BY item_code ASC")->fetchAll();
$sports    = $pdo->query("SELECT * FROM sports ORDER BY sport_no ASC")->fetchAll();

$allowed_med_ids = [];
foreach ($med_items as $mi) {
    $allowed_med_ids[(int)$mi['id']] = true;
}
$sport_by_id = [];
foreach ($sports as $sp) {
    $sport_by_id[(int)$sp['id']] = $sp;
}

// ============================================================================
// HANDLE PUBLIC / SPORT MANAGER MEDICAL REQUEST POST
// ============================================================================
$open_form = isset($_GET['edit_sport']);
$edit_sport_id = isset($_GET['edit_sport']) ? (int)$_GET['edit_sport'] : (isset($_POST['med_sport_id']) ? (int)$_POST['med_sport_id'] : (isset($_GET['sport_id']) && (int)$_GET['sport_id'] > 0 ? (int)$_GET['sport_id'] : (int)($sports[0]['id'] ?? 1)));
if (!isset($sport_by_id[$edit_sport_id]) && !empty($sports)) {
    $edit_sport_id = (int)$sports[0]['id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_public_sport_medical') {
    $open_form = true;
    $is_admin_post = is_admin_logged_in();
    $post_sport_id = (int)($_POST['med_sport_id'] ?? 0);

    if (!verify_csrf()) {
        $med_error = 'คำขอไม่ถูกต้อง (CSRF Token หมดอายุ) กรุณารีเฟรชหน้าแล้วลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && trim((string)($_POST['website_url'] ?? '')) !== '') {
        med_reg_rate_check_and_hit(true);
        usleep(300000);
        $med_error = 'ไม่สามารถทำรายการได้ กรุณาลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && med_reg_rate_check_and_hit(false)) {
        $med_error = 'ส่งข้อมูลถี่เกินกำหนด กรุณารอสักครู่ (ประมาณ 10 นาที) แล้วลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && $reg_passcode !== '' && !hash_equals(strtoupper($reg_passcode), strtoupper(trim((string)($_POST['reg_passcode'] ?? ''))))) {
        med_reg_rate_check_and_hit(true);
        usleep(300000);
        $med_error = 'รหัสลงทะเบียนสีเขียวไม่ถูกต้อง กรุณาสอบถามรหัสจากกลุ่ม LINE หรือผู้ประสานงานสีเขียว';
    } elseif (!isset($sport_by_id[$post_sport_id])) {
        $med_error = 'ไม่พบชนิดกีฬาที่เลือก กรุณาลองใหม่อีกครั้ง';
    } else {
        $req_qty = is_array($_POST['req_qty'] ?? null) ? $_POST['req_qty'] : [];
        $pdo->beginTransaction();
        try {
            $stmt_up = $pdo->prepare("
                INSERT INTO sport_medical_requests (sport_id, medical_item_id, qty)
                VALUES (:sport_id, :med_id, :qty)
                ON DUPLICATE KEY UPDATE qty = VALUES(qty)
            ");
            foreach ($allowed_med_ids as $mid => $_) {
                $q = isset($req_qty[$mid]) ? (int)$req_qty[$mid] : 0;
                $q = max(0, min(500, $q));
                $stmt_up->execute([
                    ':sport_id' => $post_sport_id,
                    ':med_id'   => $mid,
                    ':qty'      => $q,
                ]);
            }

            // รวมยอดความต้องการจากทุกกีฬาเข้าคลังกลางอัตโนมัติ
            $pdo->exec("
                UPDATE medical_items mi
                SET mi.total_required = COALESCE((
                    SELECT SUM(smr.qty)
                    FROM sport_medical_requests smr
                    WHERE smr.medical_item_id = mi.id
                ), 0)
            ");
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[GREEN-SPORT MED SAVE ERROR] ' . $e->getMessage());
            $med_error = 'เกิดข้อผิดพลาดระหว่างบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
        }

        if ($med_error === '') {
            if (!$is_admin_post) {
                med_reg_rate_check_and_hit(true);
            }
            header("Location: medical.php?sport_id={$post_sport_id}&saved=1");
            exit;
        }
    }
}

$filter_sport_id = isset($_GET['sport_id']) ? (int)$_GET['sport_id'] : 0;

// ดึงยอดที่กรอกไว้ของชนิดกีฬาที่กำลังแก้ไขในฟอร์ม
$stmt_edit = $pdo->prepare("SELECT medical_item_id, qty FROM sport_medical_requests WHERE sport_id = :sid");
$stmt_edit->execute([':sid' => $edit_sport_id]);
$edit_med_map = $stmt_edit->fetchAll(PDO::FETCH_KEY_PAIR);

// นับจำนวนรายการ (M01-M20) ที่แต่ละชนิดกีฬาขอเบิก (> 0)
$sport_req_counts = $pdo->query("
    SELECT smr.sport_id, COUNT(*) AS item_cnt
    FROM sport_medical_requests smr
    JOIN medical_items mi ON mi.id = smr.medical_item_id
    WHERE smr.qty > 0
      AND mi.item_code NOT IN ({$hidden_drink_codes})
    GROUP BY smr.sport_id
")->fetchAll(PDO::FETCH_KEY_PAIR);

$selected_edit_sport = $sport_by_id[$edit_sport_id] ?? ($sports[0] ?? null);

$sql_req = "
    SELECT smr.qty, s.id AS sport_id, s.sport_no, s.sport_name, s.manager_name,
           mi.item_code, mi.item_name, mi.unit_name, mi.unit_price
    FROM sport_medical_requests smr
    JOIN sports s ON s.id = smr.sport_id
    JOIN medical_items mi ON mi.id = smr.medical_item_id
    WHERE smr.qty > 0
      AND mi.item_code NOT IN ({$hidden_drink_codes})
";
$params_req = [];
if ($filter_sport_id > 0) {
    $sql_req .= " AND s.id = :sid";
    $params_req[':sid'] = $filter_sport_id;
}
$sql_req .= " ORDER BY s.sport_no ASC, mi.item_code ASC";

$stmt_req = $pdo->prepare($sql_req);
$stmt_req->execute($params_req);
$sport_requests = $stmt_req->fetchAll();

// จัดกลุ่มตามชนิดกีฬา
$grouped_requests = [];
foreach ($sport_requests as $row) {
    $grouped_requests[$row['sport_id']]['info'] = [
        'sport_no'   => $row['sport_no'],
        'sport_name' => $row['sport_name'],
        'manager'    => $row['manager_name'],
    ];
    $grouped_requests[$row['sport_id']]['items'][] = $row;
}

$page_title   = 'UP SPORT 2027 · รายงานเวชภัณฑ์';
$page_crumb   = 'รายงานเวชภัณฑ์';
$page_heading = 'รายงานเวชภัณฑ์';
$page_desc    = 'ดูแลโดย คณะวิทยาศาสตร์การแพทย์ (ประธานสี & พี่ต่าย) สรุปยอดรวมและเปิดให้ผู้จัดการกีฬาทั้ง 11 ชนิดกรอกความต้องการเวชภัณฑ์';
$page_icon    = '🏥';

require_once __DIR__ . '/includes/header.php';
?>

<?php if ($med_ok): ?>
  <div class="flash-ok" style="margin-bottom:16px;">✅ <?= h($med_ok) ?></div>
<?php endif; ?>
<?php if ($med_error): ?>
  <div style="background:#fee2e2; border:1px solid #fca5a5; color:#991b1b; padding:10px 14px; border-radius:10px; font-weight:700; margin-bottom:16px; font-size:0.88rem;">
    ⚠️ <?= h($med_error) ?>
  </div>
<?php endif; ?>

<!-- กล่องฟอร์มกรอกความต้องการเวชภัณฑ์สำหรับแต่ละชนิดกีฬา -->
<div id="medFormBox" class="white-shell" style="display:<?= ($open_form || $med_error) ? 'block' : 'none' ?>; border:2px solid var(--green); background:#f8fdf9;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
    <div>
      <h2 style="font-size:1.15rem; font-weight:850; color:var(--green-dark); margin:0;">📝 กรอกความต้องการเวชภัณฑ์แยกตามชนิดกีฬา (1–11)</h2>
      <p style="font-size:0.82rem; color:var(--muted); margin-top:2px;">คลิกเลือกชนิดกีฬาด้านล่าง แล้วกรอกจำนวนที่ต้องการใช้งาน — ระบบจะรวมยอดเข้าตารางคลังกลางให้อัตโนมัติ</p>
    </div>
    <button type="button" class="btn-sm" style="background:#e2e8f0; color:#0f172a; border:none; cursor:pointer;" onclick="toggleMedForm()">✕ ปิดฟอร์ม</button>
  </div>

  <!-- แถบเลือกชนิดกีฬา 1-11 -->
  <div style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:14px;">
    <?php foreach ($sports as $sp):
      $sid = (int)$sp['id'];
      $is_sel = ($sid === $edit_sport_id);
      $cnt = (int)($sport_req_counts[$sid] ?? 0);
    ?>
      <a href="medical.php?edit_sport=<?= $sid ?>#medFormBox"
         style="padding:7px 12px; border-radius:10px; font-size:0.84rem; font-weight:750; text-decoration:none; border:1px solid <?= $is_sel ? '#047857' : 'var(--line)' ?>; background:<?= $is_sel ? 'var(--green)' : '#ffffff' ?>; color:<?= $is_sel ? '#fff' : 'var(--ink)' ?>;">
        <?= (int)$sp['sport_no'] ?>. <?= h($sp['sport_name']) ?>
        <?php if ($cnt > 0): ?>
          <span style="margin-left:4px; padding:1px 6px; border-radius:99px; font-size:0.72rem; background:<?= $is_sel ? '#bef264' : '#dcfce7' ?>; color:#065f46;">
            <?= $cnt ?> รายการ
          </span>
        <?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>

  <?php if ($selected_edit_sport): ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_public_sport_medical" />
    <input type="hidden" name="med_sport_id" value="<?= (int)$selected_edit_sport['id'] ?>" />
    <div style="position:absolute; left:-9999px; opacity:0; height:0; width:0; overflow:hidden;" aria-hidden="true">
      <label>Website</label>
      <input type="text" name="website_url" value="" tabindex="-1" autocomplete="off" />
    </div>

    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px; background:#ecfdf5; padding:10px 14px; border-radius:10px; border:1px solid #a7f3d0;">
      <div>
        <strong style="color:var(--green-dark); font-size:0.98rem;">
          กำลังกรอกรายการสำหรับ: <?= (int)$selected_edit_sport['sport_no'] ?>. <?= h($selected_edit_sport['sport_name']) ?>
        </strong>
        <span style="font-size:0.82rem; color:var(--muted); margin-left:6px;">
          (ผู้จัดการทีม: <?= h($selected_edit_sport['manager_name']) ?>)
        </span>
      </div>
      <span style="font-size:0.88rem; font-weight:800; color:var(--green-dark);">
        รวมงบกีฬานี้: <span id="medLiveTotalTop">0</span> ฿
      </span>
    </div>

    <div style="overflow-x:auto; margin-bottom:14px;">
      <table class="up-table">
        <thead>
          <tr>
            <th>รหัส</th>
            <th>รายการยา / เวชภัณฑ์</th>
            <th>หน่วยนับ</th>
            <th style="text-align:right;">ราคา/หน่วย</th>
            <th style="text-align:center;">จำนวนที่ต้องการ</th>
            <th style="text-align:right;">คิดเป็นเงิน (฿)</th>
          </tr>
        </thead>
        <tbody>
          <?php
          $init_sport_cost = 0;
          $posted_qty = ($_SERVER['REQUEST_METHOD'] === 'POST' && is_array($_POST['req_qty'] ?? null)) ? $_POST['req_qty'] : null;
          foreach ($med_items as $m):
            $mid = (int)$m['id'];
            $q = ($posted_qty !== null) ? max(0, (int)($posted_qty[$mid] ?? 0)) : (int)($edit_med_map[$mid] ?? 0);
            $pr = (float)$m['unit_price'];
            $sub_c = $q * $pr;
            $init_sport_cost += $sub_c;
          ?>
          <tr class="med-input-row" style="<?= $q > 0 ? 'background:#f0fdf4;' : '' ?>">
            <td><strong><?= h($m['item_code']) ?></strong></td>
            <td>
              <strong><?= h($m['item_name']) ?></strong>
              <div style="font-size:0.75rem; color:var(--muted);"><?= h($m['category_name']) ?></div>
            </td>
            <td><?= h($m['unit_name']) ?></td>
            <td style="text-align:right;"><?= fmod($pr, 1) > 0 ? number_format($pr, 2) : number_format($pr) ?> ฿</td>
            <td style="text-align:center;">
              <input type="number" min="0" max="500" class="num-input med-qty-input" data-price="<?= $pr ?>" style="width:76px; text-align:center;" name="req_qty[<?= $mid ?>]" value="<?= $q ?>" oninput="recalcMedForm()" />
            </td>
            <td class="med-row-sub" style="text-align:right; font-weight:750; color:var(--green-dark);">
              <?= $sub_c > 0 ? number_format($sub_c) . ' ฿' : '-' ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background:#dcfce7; font-weight:850; color:var(--green-dark);">
            <td colspan="5" style="text-align:right;">รวมงบเวชภัณฑ์เฉพาะกีฬา <?= h($selected_edit_sport['sport_name']) ?></td>
            <td style="text-align:right; font-size:1.05rem;"><span id="medLiveTotalBottom"><?= number_format($init_sport_cost) ?></span> ฿</td>
          </tr>
        </tfoot>
      </table>
    </div>

    <div style="display:flex; justify-content:flex-end; align-items:flex-end; flex-wrap:wrap; gap:12px;">
      <?php if (!is_admin_logged_in() && $reg_passcode !== ''): ?>
        <div class="form-group" style="margin:0; min-width:240px;">
          <label style="font-size:0.82rem; font-weight:750;">🔑 รหัสลงทะเบียนสีเขียว *</label>
          <input type="text" name="reg_passcode" placeholder="สอบถามจากกลุ่ม LINE สีเขียว" autocomplete="off" class="form-control" required />
        </div>
      <?php endif; ?>
      <button type="submit" class="btn-primary" style="padding:10px 20px;">
        💾 บันทึกรายการของ<?= h($selected_edit_sport['sport_name']) ?>
      </button>
    </div>
  </form>
  <?php endif; ?>
</div>

<!-- ส่วนที่ 1: รายการเวชภัณฑ์รวมทั้งหมด -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <h2 style="font-size:1.2rem; font-weight:800;">1. รายการเวชภัณฑ์ประจำสีเขียว (ยอดรวมทั้งหมด)</h2>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
      <button type="button" class="btn-primary btn-sm" onclick="toggleMedForm(true)">📝 กรอกเวชภัณฑ์สำหรับชนิดกีฬา</button>
      <?php if (is_admin_logged_in()): ?>
        <a href="admin.php?tab=medical" class="btn-primary btn-sm" style="background:#0f766e;">⚙️ จัดการเวชภัณฑ์ในหน้า Admin ›</a>
      <?php endif; ?>
    </div>
  </div>
  <div style="overflow-x:auto;">
    <table class="up-table">
      <thead>
        <tr>
          <th>รหัส</th>
          <th>หมวดหมู่</th>
          <th>รายการยา / เวชภัณฑ์</th>
          <th>หน่วยนับ</th>
          <th style="text-align:center;">ยอดที่ต้องใช้</th>
          <th style="text-align:center;">มีแล้ว/ยืมได้</th>
          <th style="text-align:center;">ต้องซื้อเพิ่ม</th>
          <th style="text-align:right;">ราคา/หน่วย</th>
          <th style="text-align:right;">รวมงบซื้อ</th>
        </tr>
      </thead>
      <tbody>
        <?php
        $total_med_cost = 0;
        foreach ($med_items as $m):
          $req   = (int)$m['total_required'];
          $stock = (int)$m['in_stock_or_borrowed'];
          $to_buy = max(0, $req - $stock);
          $price = (float)$m['unit_price'];
          $cost  = $to_buy * $price;
          $total_med_cost += $cost;
        ?>
        <tr>
          <td><strong><?= h($m['item_code']) ?></strong></td>
          <td><?= h($m['category_name']) ?></td>
          <td><strong><?= h($m['item_name']) ?></strong></td>
          <td><?= h($m['unit_name']) ?></td>
          <td style="text-align:center; font-weight:700;"><?= number_format($req) ?></td>
          <td style="text-align:center;"><?= number_format($stock) ?></td>
          <td style="text-align:center; font-weight:800; color:var(--green-dark);"><?= number_format($to_buy) ?></td>
          <td style="text-align:right;"><?= fmod($price, 1) > 0 ? number_format($price, 2) : number_format($price) ?> ฿</td>
          <td style="text-align:right; font-weight:850; color:var(--green-dark);"><?= fmod($cost, 1) > 0 ? number_format($cost, 2) : number_format($cost) ?> ฿</td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr style="background:#dcfce7; font-weight:850; color:var(--green-dark);">
          <td colspan="8" style="text-align:right;">รวมงบจัดซื้อเวชภัณฑ์ทั้งสิ้น</td>
          <td style="text-align:right; font-size:1.05rem;"><?= fmod($total_med_cost, 1) > 0 ? number_format($total_med_cost, 2) : number_format($total_med_cost) ?> ฿</td>
        </tr>
      </tfoot>
    </table>
  </div>
</div>

<!-- ส่วนที่ 2: รายงานเวชภัณฑ์แยกตามชนิดกีฬา -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div>
      <h2 style="font-size:1.2rem; font-weight:800;">2. รายงานความต้องการเวชภัณฑ์แยกตามชนิดกีฬา (11 ชนิดกีฬา)</h2>
      <p style="font-size:0.84rem; color:var(--muted);">แสดงรายละเอียดว่าแต่ละชนิดกีฬาขอเบิกยาและเวชภัณฑ์รายการใดบ้าง</p>
    </div>

    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
      <button type="button" class="btn-primary btn-sm" onclick="toggleMedForm(true)">📝 กรอก/แก้ไขเวชภัณฑ์</button>
      <form method="get" style="display:flex; align-items:center; gap:8px; margin:0;">
        <label style="font-size:0.84rem; font-weight:700; color:var(--muted);">เลือกดูชนิดกีฬา:</label>
        <select name="sport_id" class="form-control" style="width:auto; padding:5px 10px;" onchange="this.form.submit()">
          <option value="0">-- แสดงทุกชนิดกีฬา --</option>
          <?php foreach ($sports as $sp): ?>
            <option value="<?= (int)$sp['id'] ?>" <?= $filter_sport_id === (int)$sp['id'] ? 'selected' : '' ?>>
              <?= (int)$sp['sport_no'] ?>. <?= h($sp['sport_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>
  </div>

  <?php if (empty($grouped_requests)): ?>
    <div style="text-align:center; padding:28px; background:#f8fcf9; border-radius:14px; border:1px dashed var(--line); color:var(--muted);">
      ยังไม่มีข้อมูลการขอเบิกเวชภัณฑ์รายชนิดกีฬา — กดปุ่ม <strong>📝 กรอกเวชภัณฑ์สำหรับชนิดกีฬา</strong> ด้านบนเพื่อเริ่มกรอกได้เลย
    </div>
  <?php else: ?>
    <?php foreach ($grouped_requests as $sid => $grp):
      $info = $grp['info'];
      $items = $grp['items'];
      $grp_total = 0;
    ?>
      <div class="date-bar">
        <span>🏅 <?= (int)$info['sport_no'] ?>. <?= h($info['sport_name']) ?> (ผู้จัดการทีม: <?= h($info['manager']) ?>)</span>
        <span style="display:inline-flex; align-items:center; gap:8px;">
          <span style="font-size:0.8rem; color:#a7f3d0;">จำนวน <?= count($items) ?> รายการ</span>
          <a href="medical.php?edit_sport=<?= (int)$sid ?>#medFormBox" style="background:rgba(255,255,255,0.18); color:#fff; padding:2px 9px; border-radius:8px; font-size:0.76rem; font-weight:750;">✏️ แก้ไข</a>
        </span>
      </div>
      <div style="overflow-x:auto; margin-bottom:14px;">
        <table class="up-table">
          <thead>
            <tr>
              <th>รหัส</th>
              <th>รายการยา / เวชภัณฑ์</th>
              <th style="text-align:center;">จำนวนที่ขอใช้</th>
              <th>หน่วยนับ</th>
              <th style="text-align:right;">ราคา/หน่วย</th>
              <th style="text-align:right;">รวมเป็นเงิน</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($items as $it):
              $q = (int)$it['qty'];
              $pr = (float)$it['unit_price'];
              $sub = $q * $pr;
              $grp_total += $sub;
            ?>
            <tr>
              <td><strong><?= h($it['item_code']) ?></strong></td>
              <td><strong><?= h($it['item_name']) ?></strong></td>
              <td style="text-align:center; font-weight:800; color:var(--green-dark);"><?= number_format($q) ?></td>
              <td><?= h($it['unit_name']) ?></td>
              <td style="text-align:right;"><?= fmod($pr, 1) > 0 ? number_format($pr, 2) : number_format($pr) ?> ฿</td>
              <td style="text-align:right; font-weight:750;"><?= fmod($sub, 1) > 0 ? number_format($sub, 2) : number_format($sub) ?> ฿</td>
            </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background:#f0fdf4; font-weight:800; color:var(--green-dark);">
              <td colspan="5" style="text-align:right;">รวมงบเวชภัณฑ์กีฬา <?= h($info['sport_name']) ?></td>
              <td style="text-align:right;"><?= fmod($grp_total, 1) > 0 ? number_format($grp_total, 2) : number_format($grp_total) ?> ฿</td>
            </tr>
          </tfoot>
        </table>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<script>
  function toggleMedForm(forceOpen) {
    var box = document.getElementById('medFormBox');
    if (!box) return;
    var show = forceOpen === true ? true : (box.style.display === 'none' || box.style.display === '');
    box.style.display = show ? 'block' : 'none';
    if (show) {
      recalcMedForm();
      box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }
  function recalcMedForm() {
    var total = 0;
    document.querySelectorAll('.med-input-row').forEach(function (row) {
      var inp = row.querySelector('.med-qty-input');
      var subCell = row.querySelector('.med-row-sub');
      if (!inp || !subCell) return;
      var q = Math.max(0, parseInt(inp.value, 10) || 0);
      var p = parseFloat(inp.getAttribute('data-price')) || 0;
      var sub = q * p;
      total += sub;
      row.style.background = q > 0 ? '#f0fdf4' : '';
      subCell.textContent = sub > 0 ? sub.toLocaleString('en-US') + ' ฿' : '-';
    });
    var fmt = total.toLocaleString('en-US');
    var topEl = document.getElementById('medLiveTotalTop');
    var botEl = document.getElementById('medLiveTotalBottom');
    if (topEl) topEl.textContent = fmt;
    if (botEl) botEl.textContent = fmt;
  }
  recalcMedForm();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
