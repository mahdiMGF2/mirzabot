<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

/** Return true only for PasarGuard (Marzban-compatible API v1) panels. */
function panel_product_supports_hwid(PDO $pdo, string $panelName): bool
{
  if ($panelName === '' || $panelName === '/all') {
    return false;
  }
  $stmt = $pdo->prepare("SELECT type, version_panel FROM marzban_panel WHERE name_panel = ? LIMIT 1");
  $stmt->execute([$panelName]);
  $panel = $stmt->fetch(PDO::FETCH_ASSOC);
  return $panel && ($panel['type'] ?? '') === 'marzban' && (string) ($panel['version_panel'] ?? '') === '1';
}

function product_hwid_limit_from_post(PDO $pdo, string $panelName): ?int
{
  if (!panel_product_supports_hwid($pdo, $panelName)) {
    return null;
  }
  $raw = trim((string) ($_POST['hwid_limit'] ?? ''));
  if ($raw === '') {
    return null; // Use PasarGuard's panel default.
  }
  if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 1000) {
    throw new InvalidArgumentException('HWID limit must be between 1 and 1000, or empty for the panel default.');
  }
  return (int) $raw;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
  csrf_check_post();
  $name = trim($_POST['name_product'] ?? '');
  if ($name === '') {
    flash('error', $textbotlang['panel']['productNameRequired']);
    header('Location: product.php');
    exit;
  }
  if (db_count($pdo, "SELECT COUNT(*) FROM product WHERE name_product = ?", [$name])) {
    flash('error', $textbotlang['panel']['productNameExists']);
    header('Location: product.php');
    exit;
  }
  $code = bin2hex(random_bytes(2));
  try {
    $panelName = trim((string) ($_POST['namepanel'] ?? ''));
    $hwidLimit = product_hwid_limit_from_post($pdo, $panelName);
    db_query(
      $pdo,
      "INSERT INTO product (name_product,code_product,price_product,Volume_constraint,Service_time,Location,agent,data_limit_reset,note,category,hide_panel,one_buy_status,hwid_limit) VALUES (?,?,?,?,?,?,?,'no_reset',?,?,'{}','0',?)",
      [$name, $code, (int) ($_POST['price_product'] ?? 0), (int) ($_POST['volume_product'] ?? 0), (int) ($_POST['time_product'] ?? 0), $panelName, $_POST['agent_product'] ?? '', $_POST['note_product'] ?? '', $_POST['category_product'] ?? '', $hwidLimit]
    );
    db_query($pdo, "UPDATE product SET display_order = id, limit_ip = ? WHERE id = ?", [max(0, (int) ($_POST['limit_ip'] ?? 0)), $pdo->lastInsertId()]);
    flash('success', $textbotlang['panel']['productAddedPrefix'] . $name . $textbotlang['panel']['productAddedSuffix']);
  } catch (Exception $e) {
    flash('error', $textbotlang['panel']['productDbError'] . $e->getMessage());
  }
  header('Location: product.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
  csrf_check_post();
  $bt = $textbotlang['panel'];
  $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
  $op = (string) ($_POST['op'] ?? '');
  $val = trim((string) ($_POST['value'] ?? ''));
  $textOps = ['category' => 'category', 'agent' => 'agent', 'location' => 'Location'];
  $fail = function ($msg) {
    flash('error', $msg);
    header('Location: product.php');
    exit;
  };
  try {
    if (!$ids) {
      $fail($bt['bulkErrNone']);
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    if (isset($textOps[$op])) {
      if ($op === 'agent' && !in_array($val, ['f', 'n', 'n2'], true)) { $fail($bt['bulkErrAgent']); }
      db_query($pdo, "UPDATE product SET {$textOps[$op]} = ? WHERE id IN ($in)", array_merge([$val], $ids));
    } elseif ($op === 'status') {
      db_query($pdo, "UPDATE product SET status_product = ? WHERE id IN ($in)", array_merge([$val === 'disable' ? 'disable' : 'active'], $ids));
    } elseif ($op === 'price_percent') {
      if (!preg_match('/^-?\d{1,3}(\.\d+)?$/', $val) || (float) $val <= -100) { $fail($bt['bulkErrPercent']); }
      $sel = $pdo->prepare("SELECT id, price_product FROM product WHERE id IN ($in)");
      $sel->execute($ids);
      $upd = $pdo->prepare("UPDATE product SET price_product = ? WHERE id = ?");
      $pdo->beginTransaction();
      foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $priceRow) {
        $upd->execute([(string) max(0, (int) round(floatval($priceRow['price_product']) * (1 + (float) $val / 100))), $priceRow['id']]);
      }
      $pdo->commit();
    } elseif ($op === 'delete') {
      db_query($pdo, "DELETE FROM product WHERE id IN ($in)", $ids);
    } else {
      $fail($bt['bulkErrOp']);
    }
    flash('success', sprintf($bt['bulkDone'], count($ids)));
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    flash('error', $bt['bulkErrPrefix'] . $e->getMessage());
  }
  header('Location: product.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
  csrf_check_post();
  $pid = (int) ($_POST['edit_id'] ?? 0);
  $name = trim($_POST['name_product'] ?? '');
  if ($pid && $name !== '') {
    try {
      $pdo->beginTransaction();
      $panelName = trim((string) ($_POST['namepanel'] ?? ''));
      $hwidLimit = product_hwid_limit_from_post($pdo, $panelName);
      db_query(
        $pdo,
        "UPDATE product SET name_product=?,price_product=?,Volume_constraint=?,Service_time=?,Location=?,agent=?,note=?,category=?,limit_ip=?,hwid_limit=? WHERE id=?",
        [$name, (int) ($_POST['price_product'] ?? 0), (int) ($_POST['volume_product'] ?? 0), (int) ($_POST['time_product'] ?? 0), $panelName, $_POST['agent_product'] ?? '', $_POST['note_product'] ?? '', $_POST['category_product'] ?? '', max(0, (int) ($_POST['limit_ip'] ?? 0)), $hwidLimit, $pid]
      );
      if (isset($_POST['position'])) {
        move_display_order($pdo, 'product', $pid, (int) $_POST['position']);
      }
      $pdo->commit();
      flash('success', $textbotlang['panel']['productEdited']);
    } catch (Exception $e) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      flash('error', $textbotlang['panel']['productErrorPrefix'] . $e->getMessage());
    }
  }
  header('Location: product.php');
  exit;
}

if (isset($_GET['delete'])) {
  csrf_check_get();
  db_query($pdo, "DELETE FROM product WHERE id = ?", [(int) $_GET['delete']]);
  flash('success', $textbotlang['panel']['productDeleted']);
  header('Location: product.php');
  exit;
}

$panels = [];
$categories = [];
try {
  $panels = db_fetchAll($pdo, "SELECT * FROM marzban_panel ORDER BY display_order, id");
  $categories = db_fetchAll($pdo, "SELECT * FROM category ORDER BY display_order, id");
} catch (Exception $e) {
}
$products = db_fetchAll($pdo, "SELECT * FROM product ORDER BY display_order, id");

$pageTitle = $textbotlang['panel']['productsTitle'];
$pageLede = $textbotlang['panel']['productsSubtitle'];
$activeNav = 'product';
include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px" class="fade-up">
  <div style="font-size:.85rem;color:var(--mute)"><?= count($products) ?> <?= $textbotlang['panel']['productsHeading'] ?></div>
  <button class="btn btn-primary" onclick="openModal('addModal')"><?= icon('plus', 14) ?> <?= $textbotlang['panel']['productAddProductBtn'] ?></button>
</div>

<form method="POST" id="bulkForm" class="card fade-up" style="margin-bottom:12px;display:none"
  data-confirm-apply="<?= htmlspecialchars($textbotlang['panel']['bulkConfirmApply']) ?>"
  data-confirm-delete="<?= htmlspecialchars($textbotlang['panel']['bulkConfirmDelete']) ?>">
  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
  <input type="hidden" name="action" value="bulk">
  <div class="card-body" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <b style="align-self:center"><span id="selCount">0</span> <?= $textbotlang['panel']['bulkSelectedSuffix'] ?></b>
    <div class="field" style="margin:0">
      <label><?= $textbotlang['panel']['bulkActionLabel'] ?></label>
      <select name="op" id="bulkOp" class="select" style="min-width:230px">
        <option value="price_percent"><?= $textbotlang['panel']['bulkOpPrice'] ?></option>
        <option value="category"><?= $textbotlang['panel']['bulkOpCategory'] ?></option>
        <option value="agent"><?= $textbotlang['panel']['bulkOpAgent'] ?></option>
        <option value="location"><?= $textbotlang['panel']['bulkOpLocation'] ?></option>
        <option value="status"><?= $textbotlang['panel']['bulkOpStatus'] ?></option>
        <option value="delete"><?= $textbotlang['panel']['bulkOpDelete'] ?></option>
      </select>
    </div>
    <div class="field bulk-val" data-op="price_percent" style="margin:0;display:none">
      <input type="number" step="any" name="value" class="input" style="max-width:200px" placeholder="<?= htmlspecialchars($textbotlang['panel']['bulkPlaceholderPercent']) ?>" disabled>
    </div>
    <div class="field bulk-val" data-op="category" style="margin:0;display:none">
      <select name="value" class="select" disabled>
        <option value=""><?= $textbotlang['panel']['bulkNoCategory'] ?></option>
        <?php foreach ($categories as $cat): ?>
          <option value="<?= htmlspecialchars($cat['remark'] ?? '') ?>"><?= htmlspecialchars($cat['remark'] ?? '') ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field bulk-val" data-op="agent" style="margin:0;display:none">
      <select name="value" class="select" disabled>
        <option value="f"><?= $textbotlang['panel']['productColType'] ?></option>
        <option value="n"><?= $textbotlang['panel']['productColLocation'] ?></option>
        <option value="n2"><?= $textbotlang['panel']['productColCategory'] ?></option>
      </select>
    </div>
    <div class="field bulk-val" data-op="location" style="margin:0;display:none">
      <select name="value" class="select" disabled>
        <option value="/all"><?= $textbotlang['panel']['bulkAllPanels'] ?></option>
        <?php foreach ($panels as $pl): ?>
          <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>"><?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field bulk-val" data-op="status" style="margin:0;display:none">
      <select name="value" class="select" disabled>
        <option value="active"><?= $textbotlang['panel']['bulkStatusActive'] ?></option>
        <option value="disable"><?= $textbotlang['panel']['bulkStatusDisable'] ?></option>
      </select>
    </div>
    <button class="btn btn-primary btn-sm" type="submit"><?= $textbotlang['panel']['bulkApplyBtn'] ?></button>
    <button class="btn btn-sm" type="button" id="bulkClear"><?= $textbotlang['panel']['bulkClearBtn'] ?></button>
  </div>
  <div class="card-body" id="bulkHint" style="padding-top:0;font-size:.82rem;color:var(--mute)"
    data-price_percent="<?= htmlspecialchars($textbotlang['panel']['bulkHintPrice']) ?>"
    data-delete="<?= htmlspecialchars($textbotlang['panel']['bulkHintDelete']) ?>"></div>
</form>

<div class="card fade-up d1">
  <?php if (empty($products)): ?>
    <div class="empty" style="padding:60px 20px">
      <svg class="ill" viewBox="0 0 200 160" fill="none" xmlns="http://www.w3.org/2000/svg">
        <rect x="40" y="30" width="120" height="100" rx="12" fill="var(--surface-3)" />
        <rect x="56" y="50" width="88" height="12" rx="6" fill="var(--border-strong)" />
        <rect x="56" y="72" width="60" height="8" rx="4" fill="var(--border)" />
        <rect x="56" y="90" width="72" height="8" rx="4" fill="var(--border)" />
        <rect x="56" y="108" width="44" height="8" rx="4" fill="var(--border)" />
        <circle cx="155" cy="125" r="22" fill="var(--accent-s)" stroke="var(--accent)" stroke-width="2" />
        <path d="M147 125h16M155 117v16" stroke="var(--accent)" stroke-width="2.5" stroke-linecap="round" />
      </svg>
      <p><?= $textbotlang['panel']['productColName'] ?></p>
      <button class="btn btn-primary" style="margin-top:14px" onclick="openModal('addModal')"><?= icon('plus', 14) ?>
        <?= $textbotlang['panel']['productColVolume'] ?></button>
    </div>
  <?php else: ?>
    <div class="toolbar">
      <div class="toolbar-title"><?= $textbotlang['panel']['productColTime'] ?> <small>(<?= count($products) ?>)</small></div>
      <div class="search-box" style="min-width:220px">
        <?= icon('search', 14) ?>
        <input type="text" placeholder="<?= htmlspecialchars($textbotlang['panel']['productSearchPlaceholder']) ?>" data-filter="prodTbl">
        <button type="button" class="search-clear">✕</button>
      </div>
    </div>
    <?php
      $usedLocs = array_values(array_unique(array_map(fn($x) => (string) ($x['Location'] ?? ''), $products)));
      $usedCats = array_values(array_unique(array_map(fn($x) => (string) ($x['category'] ?? ''), $products)));
      sort($usedLocs);
      sort($usedCats);
    ?>
    <div id="prodFilters" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;padding:0 16px 12px">
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterPanel'] ?></label>
        <select class="select" data-pf="loc">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <?php foreach ($usedLocs as $loc): ?>
            <option value="<?= htmlspecialchars($loc === '' ? '__none' : $loc) ?>"><?= htmlspecialchars($loc === '/all' ? $textbotlang['panel']['bulkAllPanels'] : ($loc === '' ? '—' : $loc)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterCategory'] ?></label>
        <select class="select" data-pf="cat">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <?php foreach ($usedCats as $cat): ?>
            <option value="<?= htmlspecialchars($cat === '' ? '__none' : $cat) ?>"><?= htmlspecialchars($cat === '' ? $textbotlang['panel']['bulkNoCategory'] : $cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterAgent'] ?></label>
        <select class="select" data-pf="agent">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <option value="f"><?= $textbotlang['panel']['productColType'] ?></option>
          <option value="n"><?= $textbotlang['panel']['productColLocation'] ?></option>
          <option value="n2"><?= $textbotlang['panel']['productColCategory'] ?></option>
        </select>
      </div>
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterStatus'] ?></label>
        <select class="select" data-pf="status">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <option value="active"><?= $textbotlang['panel']['bulkStatusActive'] ?></option>
          <option value="disable"><?= $textbotlang['panel']['bulkStatusDisable'] ?></option>
        </select>
      </div>
      <button type="button" class="btn btn-sm" id="pfReset"><?= $textbotlang['panel']['filterReset'] ?></button>
      <span id="pfCount" class="cf" style="align-self:center" data-label="<?= htmlspecialchars($textbotlang['panel']['filterShown']) ?>" data-total="<?= count($products) ?>"></span>
    </div>
    <style>.pf-hide{display:none !important}</style>
    <div class="tbl-wrap">
      <table id="prodTbl" class="tbl-xl">
        <thead>
          <tr>
            <th><input type="checkbox" id="selAll" title="<?= htmlspecialchars($textbotlang['panel']['bulkSelectAll']) ?>"></th>
            <th>#</th>
            <th><?= $textbotlang['panel']['productColPrice'] ?></th>
            <th><?= $textbotlang['panel']['productColActions'] ?></th>
            <th><?= $textbotlang['panel']['productNoProductFound'] ?></th>
            <th><?= $textbotlang['panel']['productNoProductYet'] ?></th>
            <th><?= $textbotlang['panel']['productAddProductTitle'] ?></th>
            <th><?= $textbotlang['panel']['productEditProductTitle'] ?></th>
            <th><?= $textbotlang['panel']['productFieldProductName'] ?></th>
            <th><?= $textbotlang['panel']['productFieldVolumeGb'] ?></th>
          </tr>
        </thead>
        <tbody>
          <?php $i = 1;
          foreach ($products as $p): ?>
            <tr data-loc="<?= htmlspecialchars((string) (($p['Location'] ?? '') !== '' ? $p['Location'] : '__none')) ?>" data-cat="<?= htmlspecialchars((string) (($p['category'] ?? '') !== '' ? $p['category'] : '__none')) ?>" data-agent="<?= htmlspecialchars((string) ($p['agent'] ?? '')) ?>" data-status="<?= (($p['status_product'] ?? 'active') === 'disable') ? 'disable' : 'active' ?>">
              <td><input type="checkbox" class="selRow" value="<?= (int) $p['id'] ?>"></td>
              <td class="cf"><?= $i++ ?></td>
              <td class="cs"><?= htmlspecialchars($p['name_product'] ?? '') ?></td>
              <td class="cn cs"><?= number_format((int) ($p['price_product'] ?? 0)) ?> <span class="cf"><?= $textbotlang['panel']['productFieldServiceDays'] ?></span></td>
              <td class="cn"><?= htmlspecialchars($p['Volume_constraint'] ?? '—') ?> <span class="cf">GB</span></td>
              <td class="cn"><?= htmlspecialchars($p['Service_time'] ?? '—') ?> <span class="cf"><?= $textbotlang['panel']['productFieldPriceToman'] ?></span></td>
              <td class="cf"><?= htmlspecialchars(trunc($p['Location'] ?? '—', 16)) ?></td>
              <td><?php if (!empty($p['category'])): ?><span
                    class="tag tag-info"><?= htmlspecialchars($p['category']) ?></span><?php else: ?><span
                    class="cf">—</span><?php endif; ?></td>
              <td class="cm" style="font-size:.72rem"><?= htmlspecialchars($p['code_product'] ?? '') ?></td>
              <td>
                <div style="display:flex;gap:5px">
                  <button class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productEditBtn']) ?>"
                    onclick="openEditModal(<?= htmlspecialchars(json_encode($p + ['position' => $i - 1]), ENT_QUOTES) ?>)">
                    <?= icon('edit', 13) ?>
                  </button>
                  <a href="product.php?delete=<?= (int) $p['id'] ?>&_csrf=<?= csrf_token() ?>"
                    class="btn btn-no btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productDeleteBtn']) ?>"
                    data-confirm="<?= htmlspecialchars(sprintf($textbotlang['panel']['productConfirmDeleteProduct'], $p['name_product'])) ?>">
                    <?= icon('trash', 13) ?>
                  </a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="modal-veil" id="addModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= $textbotlang['panel']['productFieldProductType'] ?></h3>
      <button class="modal-x" onclick="closeModal('addModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['productFieldDescription'] ?></label>
            <input type="text" name="name_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productNameExample']) ?>" required>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productSaveBtn'] ?></label>
            <input type="number" name="price_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productZeroValue']) ?>" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productVolumeGbSuffix'] ?></label>
            <input type="number" name="volume_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productFiftyValue']) ?>" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productCancelBtn'] ?></label>
            <input type="number" name="time_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productThirtyValue']) ?>" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productFieldLocation'] ?></label>
            <select name="category_product" class="select">
              <option value=""><?= $textbotlang['panel']['productDetailLocation'] ?></option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= htmlspecialchars($cat['remark'] ?? '') ?>">
                  <?= htmlspecialchars($cat['remark'] ?? '') ?>
                 </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productFieldCategory'] ?></label>
            <select name="namepanel" id="add_panel" class="select">
              <option value=""><?= $textbotlang['panel']['productFieldNote'] ?></option>
              <?php foreach ($panels as $pl): ?>
                <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>" data-panel-type="<?= htmlspecialchars($pl['type'] ?? '') ?>" data-panel-version="<?= htmlspecialchars((string) ($pl['version_panel'] ?? '')) ?>">
                  <?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>
                </option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productColId'] ?></label>
            <select name="agent_product" class="select">
              <option value="f"><?= $textbotlang['panel']['productColType'] ?></option>
              <option value="n"><?= $textbotlang['panel']['productColLocation'] ?></option>
              <option value="n2"><?= $textbotlang['panel']['productColCategory'] ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productLimitIp'] ?></label>
            <input type="number" min="0" name="limit_ip" class="input" value="0">
          </div>
          <div class="field hwid-field" id="addHwidField" style="display:none">
            <label><?= $textbotlang['panel']['productLimitHwid'] ?></label>
            <input type="number" min="1" max="1000" name="hwid_limit" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productHwidDefault']) ?>">
            <small class="cf"><?= $textbotlang['panel']['productHwidHelp'] ?></small>
          </div>
          <div class="field full">
            <label><?= $textbotlang['panel']['productColDescription'] ?></label>
            <input type="text" name="note_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productDescriptionOptional']) ?>">
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('plus', 13) ?> <?= $textbotlang['panel']['productColNote'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('addModal')"><?= $textbotlang['panel']['productColCreatedAt'] ?></button>
      </div>
    </form>
  </div>
</div>

<div class="modal-veil" id="editModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= $textbotlang['panel']['productDetailTitle'] ?></h3>
      <button class="modal-x" onclick="closeModal('editModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="edit_id" id="edit_id">
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['productDetailName'] ?></label>
            <input type="text" name="name_product" id="edit_name" class="input" required>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailVolume'] ?></label>
            <input type="number" name="price_product" id="edit_price" class="input" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productVolumeGbSuffix'] ?></label>
            <input type="number" name="volume_product" id="edit_volume" class="input" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailTime'] ?></label>
            <input type="number" name="time_product" id="edit_time" class="input" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productFieldPosition'] ?></label>
            <input type="number" name="position" id="edit_position" class="input" min="1" max="<?= count($products) ?>" required>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailPrice'] ?></label>
            <select name="category_product" id="edit_cat" class="select">
              <option value=""><?= $textbotlang['panel']['productDetailLocation'] ?></option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= htmlspecialchars($cat['remark'] ?? '') ?>">
                  <?= htmlspecialchars($cat['remark'] ?? '') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailType'] ?></label>
            <select name="namepanel" id="edit_panel" class="select">
              <option value=""><?= $textbotlang['panel']['productDetailLocation'] ?></option>
              <?php foreach ($panels as $pl): ?>
                <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>" data-panel-type="<?= htmlspecialchars($pl['type'] ?? '') ?>" data-panel-version="<?= htmlspecialchars((string) ($pl['version_panel'] ?? '')) ?>">
                  <?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>
                </option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailCategory'] ?></label>
            <select name="agent_product" id="edit_agent" class="select">
              <option value="f"><?= $textbotlang['panel']['productDetailDescription'] ?></option>
              <option value="n"><?= $textbotlang['panel']['productDetailNote'] ?></option>
              <option value="n2"><?= $textbotlang['panel']['productCloseBtn'] ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productLimitIp'] ?></label>
            <input type="number" min="0" name="limit_ip" id="edit_limit_ip" class="input" value="0">
          </div>
          <div class="field hwid-field" id="editHwidField" style="display:none">
            <label><?= $textbotlang['panel']['productLimitHwid'] ?></label>
            <input type="number" min="1" max="1000" name="hwid_limit" id="edit_hwid_limit" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productHwidDefault']) ?>">
            <small class="cf"><?= $textbotlang['panel']['productHwidHelp'] ?></small>
          </div>
          <div class="field full">
            <label><?= $textbotlang['panel']['productUnlimitedLabel'] ?></label>
            <input type="text" name="note_product" id="edit_note" class="input">
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('check', 13) ?> <?= $textbotlang['panel']['productDayUnit'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('editModal')"><?= $textbotlang['panel']['productTomanUnit'] ?></button>
      </div>
    </form>
  </div>
</div>

<script src="js/product.js?v=<?= filemtime(__DIR__ . '/js/product.js') ?>"></script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>