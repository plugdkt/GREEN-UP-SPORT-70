<?php
require_once __DIR__ . '/config/auth.php';

$reg_passcode = trim((string)(getenv('REG_PASSCODE') !== false ? getenv('REG_PASSCODE') : 'GREEN70'));

// IP-based rate limiter (ponytail: single-server temp-file limiter; upgrade to Redis if scaled across nodes)
function _food_reg_rate_file(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'green_sport_food_' . hash('sha256', $ip) . '.json';
}

function food_reg_rate_check_and_hit(bool $record_hit = false): bool {
    $file = _food_reg_rate_file();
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

$food_error = '';
$food_ok    = '';
if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $food_ok = 'บันทึกข้อมูลสำรวจอาหารและเครื่องดื่ม พร้อมอัปเดตยอดรวมเรียบร้อยแล้ว!';
}

$food_items = $pdo->query("SELECT * FROM food_drink_items ORDER BY item_code ASC")->fetchAll();
$sports     = $pdo->query("SELECT * FROM sports ORDER BY sport_no ASC")->fetchAll();

$allowed_food_ids = [];
foreach ($food_items as $fi) {
    $allowed_food_ids[(int)$fi['id']] = true;
}
$sport_by_id = [];
foreach ($sports as $sp) {
    $sport_by_id[(int)$sp['id']] = $sp;
}

$open_form = isset($_GET['edit_sport']);
$edit_sport_id = isset($_GET['edit_sport']) ? (int)$_GET['edit_sport'] : (isset($_POST['food_sport_id']) ? (int)$_POST['food_sport_id'] : (isset($_GET['sport_id']) && (int)$_GET['sport_id'] > 0 ? (int)$_GET['sport_id'] : (int)($sports[0]['id'] ?? 1)));
if (!isset($sport_by_id[$edit_sport_id]) && !empty($sports)) {
    $edit_sport_id = (int)$sports[0]['id'];
}

// ============================================================================
// HANDLE PUBLIC / SPORT MANAGER FOOD & DRINK SURVEY POST
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_public_sport_food') {
    $open_form = true;
    $is_admin_post = is_admin_logged_in();
    $post_sport_id = (int)($_POST['food_sport_id'] ?? 0);

    if (!verify_csrf()) {
        $food_error = 'คำขอไม่ถูกต้อง (CSRF Token หมดอายุ) กรุณารีเฟรชหน้าแล้วลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && trim((string)($_POST['website_url'] ?? '')) !== '') {
        food_reg_rate_check_and_hit(true);
        usleep(300000);
        $food_error = 'ไม่สามารถทำรายการได้ กรุณาลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && food_reg_rate_check_and_hit(false)) {
        $food_error = 'ส่งข้อมูลถี่เกินกำหนด กรุณารอสักครู่ (ประมาณ 10 นาที) แล้วลองใหม่อีกครั้ง';
    } elseif (!$is_admin_post && $reg_passcode !== '' && !hash_equals(strtoupper($reg_passcode), strtoupper(trim((string)($_POST['reg_passcode'] ?? ''))))) {
        food_reg_rate_check_and_hit(true);
        usleep(300000);
        $food_error = 'รหัสลงทะเบียนสีเขียวไม่ถูกต้อง กรุณาสอบถามรหัสจากกลุ่ม LINE หรือผู้ประสานงานสีเขียว';
    } elseif (!isset($sport_by_id[$post_sport_id])) {
        $food_error = 'ไม่พบชนิดกีฬาที่เลือก กรุณาลองใหม่อีกครั้ง';
    } else {
        $req_qty = is_array($_POST['req_qty'] ?? null) ? $_POST['req_qty'] : [];
        $note    = mb_substr(trim((string)($_POST['food_note'] ?? '')), 0, 255);

        $pdo->beginTransaction();
        try {
            $stmt_up = $pdo->prepare("
                INSERT INTO sport_food_drink_requests (sport_id, food_item_id, qty)
                VALUES (:sport_id, :food_id, :qty)
                ON DUPLICATE KEY UPDATE qty = VALUES(qty)
            ");
            foreach ($allowed_food_ids as $fid => $_) {
                $q = isset($req_qty[$fid]) ? (int)$req_qty[$fid] : 0;
                $q = max(0, min(500, $q));
                $stmt_up->execute([
                    ':sport_id' => $post_sport_id,
                    ':food_id'  => $fid,
                    ':qty'      => $q,
                ]);
            }

            $stmt_note = $pdo->prepare("
                INSERT INTO sport_food_notes (sport_id, note)
                VALUES (:sport_id, :note)
                ON DUPLICATE KEY UPDATE note = VALUES(note)
            ");
            $stmt_note->execute([
                ':sport_id' => $post_sport_id,
                ':note'     => $note !== '' ? $note : null,
            ]);

            $pdo->exec("
                UPDATE food_drink_items fi
                SET fi.total_required = COALESCE((
                    SELECT SUM(sfr.qty)
                    FROM sport_food_drink_requests sfr
                    WHERE sfr.food_item_id = fi.id
                ), 0)
            ");
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[GREEN-SPORT FOOD SAVE ERROR] ' . $e->getMessage());
            $food_error = 'เกิดข้อผิดพลาดระหว่างบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
        }

        if ($food_error === '') {
            if (!$is_admin_post) {
                food_reg_rate_check_and_hit(true);
            }
            header("Location: food.php?sport_id={$post_sport_id}&saved=1");
            exit;
        }
    }
}

// โหลดข้อมูลล่าสุดสำหรับแสดงผล
$food_items = $pdo->query("SELECT * FROM food_drink_items ORDER BY item_code ASC")->fetchAll();
$filter_sport_id = isset($_GET['sport_id']) ? (int)$_GET['sport_id'] : 0;

$stmt_edit = $pdo->prepare("SELECT food_item_id, qty FROM sport_food_drink_requests WHERE sport_id = :sid");
$stmt_edit->execute([':sid' => $edit_sport_id]);
$edit_food_map = $stmt_edit->fetchAll(PDO::FETCH_KEY_PAIR);

$sport_notes_map = $pdo->query("SELECT sport_id, note FROM sport_food_notes")->fetchAll(PDO::FETCH_KEY_PAIR);

$sport_req_counts = $pdo->query("
    SELECT sport_id, COUNT(*) AS item_cnt
    FROM sport_food_drink_requests
    WHERE qty > 0
    GROUP BY sport_id
")->fetchAll(PDO::FETCH_KEY_PAIR);

$selected_edit_sport = $sport_by_id[$edit_sport_id] ?? ($sports[0] ?? null);

$sql_req = "
    SELECT sfr.qty, s.id AS sport_id, s.sport_no, s.sport_name, s.manager_name,
           fi.item_code, fi.category_name, fi.item_name, fi.unit_name, fi.unit_price
    FROM sport_food_drink_requests sfr
    JOIN sports s ON s.id = sfr.sport_id
    JOIN food_drink_items fi ON fi.id = sfr.food_item_id
    WHERE sfr.qty > 0
";
$params_req = [];
if ($filter_sport_id > 0) {
    $sql_req .= " AND s.id = :sid";
    $params_req[':sid'] = $filter_sport_id;
}
$sql_req .= " ORDER BY s.sport_no ASC, fi.item_code ASC";

$stmt_req = $pdo->prepare($sql_req);
$stmt_req->execute($params_req);
$sport_requests = $stmt_req->fetchAll();

$grouped_requests = [];
foreach ($sport_requests as $row) {
    $grouped_requests[$row['sport_id']]['info'] = [
        'sport_no'   => $row['sport_no'],
        'sport_name' => $row['sport_name'],
        'manager'    => $row['manager_name'],
        'note'       => $sport_notes_map[$row['sport_id']] ?? '',
    ];
    $grouped_requests[$row['sport_id']]['items'][] = $row;
}

// คำนวณ KPI สรุป
$kpi_drink_cost = 0;
$kpi_dinner_qty = 0;
$kpi_dinner_cost = 0;
foreach ($food_items as $fi) {
    $req = (int)$fi['total_required'];
    $to_buy = max(0, $req - (int)$fi['in_stock_or_borrowed']);
    $cost = $to_buy * (float)$fi['unit_price'];
    if (strpos($fi['category_name'], 'อาหารเย็น') !== false) {
        $kpi_dinner_qty += $req;
        $kpi_dinner_cost += $cost;
    } else {
        $kpi_drink_cost += $cost;
    }
}
$kpi_grand_cost = $kpi_drink_cost + $kpi_dinner_cost;

$page_title   = 'UP SPORT 2027 · สำรวจอาหารและเครื่องดื่ม';
$page_crumb   = 'สำรวจอาหารและเครื่องดื่ม';
$page_heading = 'สำรวจอาหารเย็น น้ำดื่ม และเครื่องดื่มเกลือแร่';
$page_desc    = 'เปิดให้ผู้จัดการกีฬาทั้ง 11 ชนิดกรอกความต้องการน้ำดื่ม เครื่องดื่มเกลือแร่ และอาหารเย็น เพื่อสรุปงบประมาณและจัดเตรียมสวัสดิการทัพสีเขียว';
$page_icon    = '🍱';

require_once __DIR__ . '/includes/header.php';
?>

<?php if ($food_ok): ?>
  <div class="flash-ok" style="margin-bottom:16px;">✅ <?= h($food_ok) ?></div>
<?php endif; ?>
<?php if ($food_error): ?>
  <div style="background:#fee2e2; border:1px solid #fca5a5; color:#991b1b; padding:10px 14px; border-radius:10px; font-weight:700; margin-bottom:16px; font-size:0.88rem;">
    ⚠️ <?= h($food_error) ?>
  </div>
<?php endif; ?>

<!-- KPI สรุปยอดสำรวจ -->
<div class="kpi-grid">
  <div class="kpi-card blue">
    <div class="kpi-label">💧 น้ำดื่ม &amp; เครื่องดื่มเกลือแร่</div>
    <div class="kpi-val"><?= number_format($kpi_drink_cost) ?> ฿</div>
    <div class="kpi-sub">คำนวณจากยอดต้องซื้อเพิ่มทุกชนิดกีฬา</div>
  </div>
  <div class="kpi-card gold">
    <div class="kpi-label">🍱 อาหารเย็น (ปกติ / ฮาลาล / มังสวิรัติ)</div>
    <div class="kpi-val"><?= number_format($kpi_dinner_qty) ?> ชุด</div>
    <div class="kpi-sub">งบจัดซื้อประมาณการ <strong><?= number_format($kpi_dinner_cost) ?> ฿</strong></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">🟢 รวมงบอาหารและเครื่องดื่มทั้งสิ้น</div>
    <div class="kpi-val"><?= number_format($kpi_grand_cost) ?> ฿</div>
    <div class="kpi-sub">กรอกข้อมูลแล้ว <strong><?= count($sport_req_counts) ?> / <?= count($sports) ?></strong> ชนิดกีฬา</div>
  </div>
</div>

<!-- กล่องฟอร์มกรอกสำรวจอาหารและเครื่องดื่มรายชนิดกีฬา -->
<div id="foodFormBox" class="white-shell" style="display:<?= ($open_form || $food_error) ? 'block' : 'none' ?>; border:2px solid var(--green); background:#f8fdf9;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
    <div>
      <h2 style="font-size:1.15rem; font-weight:850; color:var(--green-dark); margin:0;">📝 กรอกยอดอาหารเย็น น้ำดื่ม และเครื่องดื่ม (แยกตามชนิดกีฬา 1–11)</h2>
      <p style="font-size:0.82rem; color:var(--muted); margin-top:2px;">คลิกเลือกชนิดกีฬาด้านล่าง แล้วกรอกจำนวนที่ต้องการ — ระบบจะรวมยอดเข้าตารางสรุปรวมให้อัตโนมัติ</p>
    </div>
    <button type="button" class="btn-sm" style="background:#e2e8f0; color:#0f172a; border:none; cursor:pointer;" onclick="toggleFoodForm()">✕ ปิดฟอร์ม</button>
  </div>

  <!-- แถบเลือกชนิดกีฬา 1-11 -->
  <div style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:14px;">
    <?php foreach ($sports as $sp):
      $sid = (int)$sp['id'];
      $is_sel = ($sid === $edit_sport_id);
      $cnt = (int)($sport_req_counts[$sid] ?? 0);
    ?>
      <a href="food.php?edit_sport=<?= $sid ?>#foodFormBox"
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

  <?php if ($selected_edit_sport):
    $cur_note = ($_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['food_note'] ?? '') : (string)($sport_notes_map[$edit_sport_id] ?? '');
  ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_public_sport_food" />
    <input type="hidden" name="food_sport_id" value="<?= (int)$selected_edit_sport['id'] ?>" />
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
        รวมงบกีฬานี้: <span id="foodLiveTotalTop">0</span> ฿
      </span>
    </div>

    <div style="overflow-x:auto; margin-bottom:14px;">
      <table class="up-table">
        <thead>
          <tr>
            <th>รหัส</th>
            <th>รายการอาหาร / เครื่องดื่ม</th>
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
          foreach ($food_items as $f):
            $fid = (int)$f['id'];
            $q = ($posted_qty !== null) ? max(0, (int)($posted_qty[$fid] ?? 0)) : (int)($edit_food_map[$fid] ?? 0);
            $pr = (float)$f['unit_price'];
            $sub_c = $q * $pr;
            $init_sport_cost += $sub_c;
          ?>
          <tr class="food-input-row" style="<?= $q > 0 ? 'background:#f0fdf4;' : '' ?>">
            <td><strong><?= h($f['item_code']) ?></strong></td>
            <td>
              <strong><?= h($f['item_name']) ?></strong>
              <div style="font-size:0.75rem; color:var(--muted);"><?= h($f['category_name']) ?></div>
            </td>
            <td><?= h($f['unit_name']) ?></td>
            <td style="text-align:right;"><?= fmod($pr, 1) > 0 ? number_format($pr, 2) : number_format($pr) ?> ฿</td>
            <td style="text-align:center;">
              <input type="number" min="0" max="500" class="num-input food-qty-input" data-price="<?= $pr ?>" style="width:76px; text-align:center;" name="req_qty[<?= $fid ?>]" value="<?= $q ?>" oninput="recalcFoodForm()" />
            </td>
            <td class="food-row-sub" style="text-align:right; font-weight:750; color:var(--green-dark);">
              <?= $sub_c > 0 ? number_format($sub_c) . ' ฿' : '-' ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background:#dcfce7; font-weight:850; color:var(--green-dark);">
            <td colspan="5" style="text-align:right;">รวมงบอาหารและเครื่องดื่มกีฬา <?= h($selected_edit_sport['sport_name']) ?></td>
            <td style="text-align:right; font-size:1.05rem;"><span id="foodLiveTotalBottom"><?= number_format($init_sport_cost) ?></span> ฿</td>
          </tr>
        </tfoot>
      </table>
    </div>

    <div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:12px;">
      <div class="form-group" style="margin:0; flex:1; min-width:240px;">
        <label style="font-size:0.82rem; font-weight:750;">หมายเหตุ / แพ้อาหาร / เวลานัดรับ (ถ้ามี)</label>
        <input type="text" name="food_note" value="<?= h($cur_note) ?>" placeholder="เช่น แพ้อาหารทะเล 1 คน, ขอรับน้ำเย็นก่อนแข่ง 16.30 น." class="form-control" maxlength="255" />
      </div>
      <?php if (!is_admin_logged_in() && $reg_passcode !== ''): ?>
        <div class="form-group" style="margin:0; min-width:220px;">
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

<!-- ส่วนที่ 1: สรุปยอดรวมอาหารและเครื่องดื่มทุกชนิดกีฬา -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <h2 style="font-size:1.2rem; font-weight:800;">1. สรุปยอดรวมอาหารและเครื่องดื่มทัพสีเขียว (ทุกชนิดกีฬา)</h2>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
      <button type="button" class="btn-primary btn-sm" onclick="toggleFoodForm(true)">📝 กรอกยอดอาหาร/เครื่องดื่มสำหรับชนิดกีฬา</button>
      <?php if (is_admin_logged_in()): ?>
        <a href="admin.php?tab=food" class="btn-primary btn-sm" style="background:#0f766e;">⚙️ จัดการราคา/สต๊อกในหน้า Admin ›</a>
      <?php endif; ?>
    </div>
  </div>
  <div style="overflow-x:auto;">
    <table class="up-table">
      <thead>
        <tr>
          <th>รหัส</th>
          <th>หมวดหมู่</th>
          <th>รายการอาหาร / เครื่องดื่ม</th>
          <th>หน่วยนับ</th>
          <th style="text-align:center;">ยอดที่ต้องใช้</th>
          <th style="text-align:center;">มีแล้ว/สนับสนุน</th>
          <th style="text-align:center;">ต้องซื้อเพิ่ม</th>
          <th style="text-align:right;">ราคา/หน่วย</th>
          <th style="text-align:right;">รวมงบซื้อ</th>
        </tr>
      </thead>
      <tbody>
        <?php
        $total_food_cost = 0;
        foreach ($food_items as $f):
          $req    = (int)$f['total_required'];
          $stock  = (int)$f['in_stock_or_borrowed'];
          $to_buy = max(0, $req - $stock);
          $price  = (float)$f['unit_price'];
          $cost   = $to_buy * $price;
          $total_food_cost += $cost;
        ?>
        <tr>
          <td><strong><?= h($f['item_code']) ?></strong></td>
          <td><?= h($f['category_name']) ?></td>
          <td><strong><?= h($f['item_name']) ?></strong></td>
          <td><?= h($f['unit_name']) ?></td>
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
          <td colspan="8" style="text-align:right;">รวมงบจัดซื้ออาหารและเครื่องดื่มทั้งสิ้น</td>
          <td style="text-align:right; font-size:1.05rem;"><?= fmod($total_food_cost, 1) > 0 ? number_format($total_food_cost, 2) : number_format($total_food_cost) ?> ฿</td>
        </tr>
      </tfoot>
    </table>
  </div>
</div>

<!-- ส่วนที่ 2: รายละเอียดแยกตามชนิดกีฬา -->
<div class="white-shell">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div>
      <h2 style="font-size:1.2rem; font-weight:800;">2. รายงานความต้องการอาหารและเครื่องดื่มแยกตามชนิดกีฬา (11 ชนิดกีฬา)</h2>
      <p style="font-size:0.84rem; color:var(--muted);">แสดงรายละเอียดยอดน้ำดื่ม เครื่องดื่มเกลือแร่ และอาหารเย็นของแต่ละชนิดกีฬา</p>
    </div>

    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
      <button type="button" class="btn-primary btn-sm" onclick="toggleFoodForm(true)">📝 กรอก/แก้ไขรายการ</button>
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
      ยังไม่มีข้อมูลการสำรวจอาหารและเครื่องดื่มรายชนิดกีฬา — กดปุ่ม <strong>📝 กรอกยอดอาหาร/เครื่องดื่มสำหรับชนิดกีฬา</strong> ด้านบนเพื่อเริ่มกรอกได้เลย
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
          <a href="food.php?edit_sport=<?= (int)$sid ?>#foodFormBox" style="background:rgba(255,255,255,0.18); color:#fff; padding:2px 9px; border-radius:8px; font-size:0.76rem; font-weight:750;">✏️ แก้ไข</a>
        </span>
      </div>
      <?php if (!empty($info['note'])): ?>
        <div style="background:#fefce8; border:1px solid #fde68a; color:#854d0e; padding:8px 12px; border-radius:8px; font-size:0.82rem; font-weight:650; margin-bottom:8px;">
          📌 หมายเหตุ: <?= h($info['note']) ?>
        </div>
      <?php endif; ?>
      <div style="overflow-x:auto; margin-bottom:14px;">
        <table class="up-table">
          <thead>
            <tr>
              <th>รหัส</th>
              <th>รายการอาหาร / เครื่องดื่ม</th>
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
              <td colspan="5" style="text-align:right;">รวมงบอาหารและเครื่องดื่มกีฬา <?= h($info['sport_name']) ?></td>
              <td style="text-align:right;"><?= fmod($grp_total, 1) > 0 ? number_format($grp_total, 2) : number_format($grp_total) ?> ฿</td>
            </tr>
          </tfoot>
        </table>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<script>
  function toggleFoodForm(forceOpen) {
    var box = document.getElementById('foodFormBox');
    if (!box) return;
    var show = forceOpen === true ? true : (box.style.display === 'none' || box.style.display === '');
    box.style.display = show ? 'block' : 'none';
    if (show) {
      recalcFoodForm();
      box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }
  function recalcFoodForm() {
    var total = 0;
    document.querySelectorAll('.food-input-row').forEach(function (row) {
      var inp = row.querySelector('.food-qty-input');
      var subCell = row.querySelector('.food-row-sub');
      if (!inp || !subCell) return;
      var q = Math.max(0, parseInt(inp.value, 10) || 0);
      var p = parseFloat(inp.getAttribute('data-price')) || 0;
      var sub = q * p;
      total += sub;
      row.style.background = q > 0 ? '#f0fdf4' : '';
      subCell.textContent = sub > 0 ? sub.toLocaleString('en-US') + ' ฿' : '-';
    });
    var fmt = total.toLocaleString('en-US');
    var topEl = document.getElementById('foodLiveTotalTop');
    var botEl = document.getElementById('foodLiveTotalBottom');
    if (topEl) topEl.textContent = fmt;
    if (botEl) botEl.textContent = fmt;
  }
  recalcFoodForm();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
