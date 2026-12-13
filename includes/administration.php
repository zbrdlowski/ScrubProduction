<?php
declare(strict_types=1);

require_once __DIR__ . '/administration_navigation.php';

$links = administrationLinks();
if (!$links) {
    http_response_code(403);
    echo '<div class="alert alert-danger">You do not have access to any administration pages.</div>';
    return;
}

$groups = [];
foreach ($links as $page => [$group, $label, $description, $icon]) {
    $groups[$group][$page] = [$label, $description, $icon];
}
$h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<section class="container-fluid" aria-labelledby="administration-heading">
  <h1 class="h3 mb-4" id="administration-heading">Administration</h1>
  <?php foreach ($groups as $group => $entries): ?>
    <h2 class="h5 mb-3"><?= $h($group) ?></h2>
    <div class="row mb-3">
      <?php foreach ($entries as $page => [$label, $description, $icon]): ?>
        <div class="col-md-6 col-xl-4 mb-3">
          <a class="card card-outline card-info h-100 mb-0 text-reset text-decoration-none"
             href="index.php?page=<?= $h($page) ?>">
            <div class="card-body d-flex align-items-start">
              <i class="fas fa-<?= $h($icon) ?> fa-fw text-info mt-1 mr-3" aria-hidden="true"></i>
              <div>
                <h3 class="h6 mb-1"><?= $h($label) ?></h3>
                <p class="small text-muted mb-0"><?= $h($description) ?></p>
              </div>
            </div>
          </a>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
</section>
