<?php
$pagerLink = fn($p) => '?' . http_build_query($pagerQuery + ['page' => $p]);
?>
<div class="tbl-foot">
  <span><?= number_format($total) ?> <?= $pagerLabel ?> <?= $page ?> <?= $textbotlang['panel']['pagerOf'] ?> <?= $totalPages ?></span>
  <div class="pager">
    <a class="<?= $page <= 1 ? 'dis' : '' ?>" href="<?= $pagerLink(max(1, $page - 1)) ?>">‹</a>
    <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
      <a class="<?= $p === $page ? 'cur' : '' ?>" href="<?= $pagerLink($p) ?>"><?= $p ?></a>
    <?php endfor; ?>
    <a class="<?= $page >= $totalPages ? 'dis' : '' ?>" href="<?= $pagerLink(min($totalPages, $page + 1)) ?>">›</a>
  </div>
</div>
