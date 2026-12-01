<?php use App\Core\Security; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-1">ثبت در راهکاران</h4>
        <div class="text-muted small">پیش‌نمایش آخرین ردیف تأییدشده هر کالا و توافق پرداخت؛ فعلاً فقط خواندنی.</div>
    </div>
    <?php if ($connectionStatus): ?>
        <span class="badge text-bg-success">اتصال آزمایشی برقرار</span>
    <?php else: ?>
        <span class="badge text-bg-danger">اتصال آزمایشی برقرار نیست</span>
    <?php endif; ?>
</div>

<?php if ($connectionStatus): ?>
    <div class="alert alert-success py-2">
        مقصد تأییدشده:
        <strong><?= Security::e($connectionStatus['server']) ?></strong>
        /
        <strong><?= Security::e($connectionStatus['database']) ?></strong>
    </div>
<?php endif; ?>

<?php if ($connectionError): ?>
    <div class="alert alert-danger">
        <strong>خطا در اتصال یا خواندن دیتابیس آزمایشی:</strong>
        <?= Security::e($connectionError) ?>
    </div>
<?php endif; ?>

<form method="get" action="/pricing/public/rahkaran/registration" class="row g-2 mb-3">
    <div class="col-md-5">
        <input class="form-control" type="search" name="q" value="<?= Security::e($q) ?>" placeholder="جستجو بر اساس کد کالا یا منبع">
    </div>
    <div class="col-auto"><button class="btn btn-secondary" type="submit">جستجو</button></div>
    <div class="col-auto d-flex align-items-center text-muted">تعداد کالاها: <?= number_format(count($items)) ?></div>
</form>

<?php if (!$connectionError && !$items): ?>
    <div class="alert alert-info">مورد تأییدشده و ثبت‌نشده‌ای برای نمایش وجود ندارد.</div>
<?php elseif ($items): ?>
    <div class="table-responsive">
        <table class="table table-sm table-striped table-hover align-middle">
            <thead>
                <tr>
                    <th>نوع</th>
                    <th>کد کالا</th>
                    <th>نام کالا</th>
                    <th>تاریخ استعلام</th>
                    <th>واحد راهکاران</th>
                    <th>توافق‌های پرداخت و قیمت نهایی</th>
                    <th>شناسه‌های رصد</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><span class="badge text-bg-<?= $item['type'] === 'queue' ? 'success' : ($item['type'] === 'bulk' ? 'primary' : 'secondary') ?>"><?= Security::e($item['type_title']) ?></span></td>
                    <td><?= Security::e($item['code']) ?></td>
                    <td><?= Security::e($item['name'] ?: 'نام کالا در دیتابیس آزمایشی پیدا نشد') ?></td>
                    <td class="text-nowrap"><?= Security::e($item['date_jalali']) ?></td>
                    <td><?= Security::e($item['unit']) ?></td>
                    <td>
                        <?php foreach ($item['rows'] as $row): ?>
                            <div class="small">
                                <?= Security::e($row['agreement']) ?>:
                                <strong><?= number_format($row['net'], 2) ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </td>
                    <td class="small"><?= Security::e(implode('، ', array_column($item['rows'], 'id'))) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
