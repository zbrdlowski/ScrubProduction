<?php // Shared manual-transfer editor; only rendered inside Transfer D-base. ?>
<div class="modal fade pb-modal" lang="<?= pb_language() ?>" id="pb-manual-transfer-modal" tabindex="-1" role="dialog" aria-labelledby="pb-manual-transfer-title"><div class="modal-dialog modal-lg"><div class="modal-content">
<div class="modal-header"><h3 class="modal-title h5" id="pb-manual-transfer-title"><?= pb_h(pb_t('New manual transfer')) ?></h3><button type="button" class="close" data-dismiss="modal" aria-label="<?= pb_h(pb_t('Close')) ?>">&times;</button></div>
<form id="pb-manual-transfer-form"><div class="modal-body">
<div id="pb-manual-transfer-error" class="alert alert-danger" role="alert" hidden></div><button type="button" id="pb-manual-transfer-retry" class="btn btn-outline-info mb-3" hidden><?= pb_h(pb_t('Retry')) ?></button>
<div class="row">
<div class="form-group col-md-8"><label for="pb-manual-title"><?= pb_h(pb_t('Product name')) ?> *</label><input class="form-control" id="pb-manual-title" name="title" type="text" maxlength="255" required></div>
<div class="form-group col-md-4"><label for="pb-manual-source_sku"><?= pb_h(pb_t('Order No. / SKU')) ?></label><input class="form-control" id="pb-manual-source_sku" name="source_sku" type="text" maxlength="255"></div>
<div class="form-group col-md-8"><label for="pb-manual-design_name"><?= pb_h(pb_t('Graphics design')) ?></label><input class="form-control" id="pb-manual-design_name" name="design_name" type="text" maxlength="150" list="pb-manual-designs"></div>
<div class="form-group col-md-4"><label for="pb-manual-version_name"><?= pb_h(pb_t('Version')) ?></label><input class="form-control" id="pb-manual-version_name" name="version_name" type="text" maxlength="100" list="pb-manual-versions"></div>
<div class="form-group col-12">
  <label id="pb-manual-category-label" for="pb-manual-category"><?= pb_h(pb_t('Category & compatibility')) ?></label>
  <button type="button" class="btn btn-outline-info pb-category-trigger w-100" id="pb-manual-category"
    aria-expanded="false" aria-controls="pb-manual-category-picker" aria-labelledby="pb-manual-category-label pb-manual-category-value">
    <i class="fas fa-motorcycle mr-2" aria-hidden="true"></i><span id="pb-manual-category-value"></span><i class="fas fa-chevron-right ml-auto" aria-hidden="true"></i>
  </button>
  <div id="pb-manual-category-picker" class="mt-3" hidden>
    <div id="pb-model-error" class="alert alert-danger" role="alert" hidden></div>
    <div class="form-group">
      <label for="pb-model-search"><?= pb_h(pb_t('Search brand, model, years or modelcode…')) ?></label>
      <input type="search" id="pb-model-search" class="form-control" autocomplete="off">
    </div>
    <div id="pb-model-tree" class="pb-model-tree" aria-label="<?= pb_h(pb_t('Category & compatibility')) ?>"></div>
    <ul id="pb-model-selected" class="mt-2"></ul>
    <div class="d-flex flex-wrap mt-2 pb-actions">
      <button type="button" class="btn btn-sm btn-outline-secondary" id="pb-model-clear"><?= pb_h(pb_t('Clear selection')) ?></button>
      <button type="button" class="btn btn-sm btn-secondary" id="pb-manual-category-cancel"><?= pb_h(pb_t('Cancel')) ?></button>
      <button type="button" class="btn btn-sm btn-info" id="pb-model-apply"><?= pb_h(pb_t('Use category')) ?></button>
    </div>
  </div>
</div>
</div><datalist id="pb-manual-designs"></datalist><datalist id="pb-manual-versions"></datalist>
</div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss="modal"><?= pb_h(pb_t('Cancel')) ?></button><button type="submit" class="btn btn-success" id="pb-manual-transfer-save"><?= pb_h(pb_t('Save transfer')) ?></button></div></form></div></div></div>
