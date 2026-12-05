<?php
use App\Core\Auth;
use App\Core\Security;
use App\Services\PermissionService;
use App\Support\Jalali;
?>
<div class="table-wrap">
<table class="table table-bordered table-hover align-middle">
<thead>
<tr>
    <th>کد</th>
    <th>نام کالا</th>
    <th>علامت کالا</th>
    <th>کارشناس</th>
    <th>موجودی راهکاران</th>
    <th>اعلامیه راهکاران</th>
    <th>فاکتور راهکاران</th>
    <th>رصد بازار</th>
    <th>وضعیت</th>
    <th>عملیات</th>
</tr>
</thead>
<tbody>
<?php if (!$products): ?>
<tr><td colspan="10" class="text-center">رکوردی یافت نشد.</td></tr>
<?php endif; ?>

<?php foreach ($products as $p):
    $status = (string) ($p['row_status'] ?? 'neutral');
    $clickable = in_array($status, ['yellow', 'orange', 'red'], true) && PermissionService::allows(Auth::userId(), 'prices.edit');
    $cls = 'status-' . $status;
    $rahkaran = $p['rahkaran'] ?? null;
    $required = (int) ($p['required_sources'] ?? 0);
    $marketPrices = $prices[(string) $p['product_code']] ?? [];
    $marketObservationUrl = '/pricing/public/prices/0/edit?product_code='
        . rawurlencode((string) $p['product_code'])
        . '&product_name='
        . rawurlencode((string) $p['product_name'])
        . '&unit_id='
        . rawurlencode((string) ($p['unit_id'] ?? 0))
        . '&unit_name='
        . rawurlencode((string) ($p['unit_name'] ?? ''))
        . '&required_sources='
        . rawurlencode((string) $required);
    $marketHistoryUrl = '/pricing/public/prices/0/history?product_code='
        . rawurlencode((string) $p['product_code'])
        . '&product_name='
        . rawurlencode((string) $p['product_name'])
        . '&unit_id='
        . rawurlencode((string) ($p['unit_id'] ?? 0))
        . '&unit_name='
        . rawurlencode((string) ($p['unit_name'] ?? ''));
?>
<tr class="<?= Security::e($cls) ?> <?= $clickable ? 'price-action-row' : '' ?>"
    <?php if ($clickable): ?>data-href="<?= Security::e($marketObservationUrl) ?>" title="برای ثبت رصد بازار دوبار کلیک کنید"<?php endif; ?>>
    <td><?= Security::e((string) $p['product_code']) ?></td>
    <td><?= Security::e((string) $p['product_name']) ?></td>
    <td><?= Security::e((string) ($rahkaran['secondcode'] ?? '')) ?></td>
                        <td><?= Security::e((string) ($p['expert'] ?? '')) ?></td>

    <td>
        <?php if ($rahkaran): ?>
            <?= \App\Support\NumberFormatter::money($rahkaran['MajorUnit_Remaining'] ?? 0) ?>
        <?php else: ?>
            —
        <?php endif; ?>
    </td>

    <td>
        <?php if ($rahkaran): ?>
            <div><strong><?= \App\Support\NumberFormatter::money($rahkaran['Announcement_price'] ?? 0) ?></strong> <?= Security::e((string) ($rahkaran['Announcement_unit'] ?? '')) ?></div>
            <div class="small text-muted">
                <?= Security::e((string) ($rahkaran['Announcement_date'] ?? '')) ?>
                · <?= (int) ($rahkaran['Announcement_diff'] ?? 0) ?> روز
            </div>
        <?php else: ?>
            —
        <?php endif; ?>
    </td>

    <td>
        <?php if ($rahkaran && $rahkaran['invoice_price'] !== null): ?>
            <div><strong><?= \App\Support\NumberFormatter::money($rahkaran['invoice_price']) ?></strong> <?= Security::e((string) ($rahkaran['invoice_unit'] ?? '')) ?></div>
            <div class="small text-muted">
                <?= Security::e((string) ($rahkaran['invoice_date'] ?? '')) ?>
                <?php if ($rahkaran['invoice_diff'] !== null): ?> · <?= (int) $rahkaran['invoice_diff'] ?> روز<?php endif; ?>
            </div>
        <?php else: ?>
            —
        <?php endif; ?>
    </td>

    <td>
        <?php if ($marketPrices): ?>
            <?php foreach ($marketPrices as $group): ?>
                <div class="mb-2">
                    <strong><?= Security::e((string) ($group['PaymentAgreementTitle'] ?? 'بدون توافق پرداخت')) ?></strong>
                    <?php if (!empty($group['warning'])): ?>
                        <div class="small text-danger fw-bold">
                            هشدار: اختلاف دو قیمت این توافق پرداخت بیش از دو برابر است؛ میانگین محاسبه نشده است.
                        </div>
                    <?php else: ?>
                        · میانگین:
                        <strong><?= \App\Support\NumberFormatter::money($group['average_price']) ?> <?= Security::e((string) ($p['unit_name'] ?? '')) ?></strong>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            —
        <?php endif; ?>
    </td>

    <td>
        <?php if ($status === 'yellow'): ?>
            حداقل <?= $required ?> قیمت
        <?php elseif ($status === 'orange'): ?>
            حداقل <?= $required ?> قیمت
        <?php elseif ($status === 'red'): ?>
            <?= $required ?> قیمت الزامی
        <?php else: ?>
            —
        <?php endif; ?>
    </td>

    <td class="text-nowrap">
        <?php if (PermissionService::allows(Auth::userId(), 'prices.edit')): ?>
            <a class="btn btn-sm btn-outline-primary" href="<?= Security::e($marketObservationUrl) ?>">رصد بازار</a>
            <a class="btn btn-sm btn-outline-secondary" href="<?= Security::e($marketHistoryUrl) ?>">تاریخچه</a>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
