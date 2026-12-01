<?php use App\\Core\\Security; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h4 class="mb-1">ثبت در راهکاران</h4><div class="text-muted small">پیش‌نمایش موارد تأییدشده؛ در این نسخه هیچ داده‌ای در راهکاران ثبت نمی‌شود.</div></div>
    <span class="badge text-bg-info">فقط پیش‌نمایش</span>
</div>
<form method="get" action="/pricing/public/rahkaran/registration" class="row g-2 mb-3">
    <div class="col-md-5"><input class="form-control" type="search" name="q" value="<?= Security::e($q) ?>" placeholder="جستجو بر اساس کد کالا یا نام هدر"></div>
    <div class="col-auto"><button class="btn btn-secondary" type="submit">جستجو</button></div>
    <div class="col-auto d-flex align-items-center text-muted">تعداد هدرها: <?= number_format(count($headers)) ?></div>
</form>
<?php if (!$headers): ?>
    <div class="alert alert-info">مورد تأییدشده‌ای برای نمایش وجود ندارد.</div>
<?php else: ?>
    <div class="accordion" id="rahkaran-preview">
    <?php foreach ($headers as $i => $header): ?>
        <div class="accordion-item mb-2 border rounded">
            <h2 class="accordion-header" id="rh-head-<?= $i ?>">
                <button class="accordion-button <?= $i ? 'collapsed' : '' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#rh-body-<?= $i ?>">
                    <span class="badge text-bg-<?= $header['type']==='queue'?'success':($header['type']==='bulk'?'primary':'secondary') ?> me-2"><?= Security::e($header['type_title']) ?></span>
                    <strong><?= Security::e($header['title']) ?></strong>
                    <span class="small text-muted ms-3"><?= number_format($header['product_count']) ?> کالا · <?= number_format($header['record_count']) ?> ردیف تأییدشده</span>
                </button>
            </h2>
            <div id="rh-body-<?= $i ?>" class="accordion-collapse collapse <?= $i===0?'show':'' ?>" data-bs-parent="#rahkaran-preview">
                <div class="accordion-body">
                    <div class="table-responsive">
                        <table class="table table-sm table-striped align-middle">
                            <thead><tr><th>کد کالا</th><th>نام کالا</th><th>تاریخ</th><th>واحد</th><th>توافق پرداخت</th><th>قیمت</th><th>قیمت نهایی</th><th>شناسه رصد</th></tr></thead>
                            <tbody>
                            <?php foreach ($header['products'] as $product): foreach ($product['rows'] as $row): ?>
                                <tr>
                                    <td><?= Security::e($product['code']) ?></td>
                                    <td><?= Security::e($product['name']) ?></td>
                                    <td><?= Security::e($product['date']) ?></td>
                                    <td><?= Security::e($product['unit']) ?></td>
                                    <td><?= Security::e($row['agreement']) ?></td>
                                    <td><?= number_format($row['price'], 2) ?></td>
                                    <td><?= number_format($row['net'] > 0 ? $row['net'] : ($row['gross'] > 0 ? $row['gross'] : $row['price']), 2) ?></td>
                                    <td><?= (int)$row['id'] ?></td>
                                </tr>
                            <?php endforeach; endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
<?php endif; ?>
