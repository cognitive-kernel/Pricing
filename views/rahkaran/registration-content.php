<?php use App\Core\Security; ?>
<?php
$priceListFields = [
    'PriceListID','ConfirmationDate','CreationDate','Creator','CurrencyRef','EndDate',
    'FeeMapperPolicyRef','FeePolicyRef','LastModificationDate','LastModifier','Number',
    'PriceListParametersRef','PriceListType','SalesDocumentType','StartDate','State','Title'
];
$priceListItemFields = [
    'PriceListItemID','AdditionTolerance','BatchRef','CurrencyRef','Definitiveness','Fee',
    'PackageRef','PartTrackingFactorRef1','PartTrackingFactorRef2','PartTrackingFactorRef3',
    'PartTrackingFactorRef4','PartTrackingFactorRef5','PriceListRef','ProductGroupRef',
    'ProductRef','ProductUnitRef','Quantity','ReductionTolerance','RowNumber',
    'TrackingFactor1','TrackingFactor2','TrackingFactor3','TrackingFactor4','TrackingFactor5',
    'TrackingFactorInputMode1','TrackingFactorInputMode2','TrackingFactorInputMode3',
    'TrackingFactorInputMode4','TrackingFactorInputMode5','TrackingFactorValue','Weight'
];
$priceListResultFields = [
    'PriceListResultRowID','BrokerRef','CustomerRef','DistributorRef','DivisionRef',
    'GroupCustomerRef','InventoryRef','PaymentAgreementRef','PlantRef','PriceListRef',
    'ProductPackRef','RegionalDivisionRef','RouteRef','SalesAreaRef','SalesChannelRef',
    'SalesGroupRef','SalesOfficeRef','SalesOrganizationRef','SalesTerritoryRef','SalesTypeRef',
    'ShippingPointRef','TermOfDeliveryRef','TermOfPaymentRef','Type','Weight'
];
$insertFields = array_merge($priceListFields, $priceListItemFields, $priceListResultFields);
$maxAgreements = 0;
foreach ($items as $group) $maxAgreements = max($maxAgreements, count($group['rows']));
$registeredCount = max(0, (int)($_GET['registered'] ?? 0));
$registrationError = (string)($_GET['registration_error'] ?? '');
$registrationMessage = (string)($_GET['registration_message'] ?? '');
?>
<?php if ($registeredCount > 0): ?><div class="alert alert-success">تعداد گروه‌های ثبت‌شده: <?= number_format($registeredCount) ?></div><?php endif; ?>
<?php if ($registrationError !== ''): ?><div class="alert alert-danger"><?= $registrationError === 'partial_failure' ? 'بعضی گروه‌ها ثبت شدند و ادامه عملیات با خطا متوقف شد.' : 'ثبت انجام نشد.' ?><?php if ($registrationMessage !== ''): ?><div class="mt-2 small"><?= Security::e($registrationMessage) ?></div><?php endif; ?></div><?php endif; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-1">ثبت در راهکاران</h4>
        <div class="text-muted small">آخرین ردیف تأییدشده هر توافق پرداخت نمایش داده می‌شود؛ فقط گروه‌هایی که انتخاب می‌کنید ثبت می‌شوند. توافق‌های انتخاب‌شده با کد کالای یکسان، تاریخ استعلام یکسان در سطح روز و مبلغ خالص یکسان، در یک سربرگ قرار می‌گیرند. مقصد ثبت فقط دیتابیس آزمایشی است.</div>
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
    <div class="col-auto d-flex align-items-center text-muted">تعداد گروه‌های قیمت: <?= number_format(count($items)) ?></div>
</form>

<?php if (!$connectionError && !$items): ?>
    <div class="alert alert-info">مورد تأییدشده و ثبت‌نشده‌ای برای نمایش وجود ندارد.</div>
<?php elseif ($items): ?>
    <div class="alert alert-info py-2">
        ثبت فقط ردیف‌های انتخاب‌شده را بررسی می‌کند و توافق‌های انتخاب‌شده را بر اساس کد کالا، تاریخ استعلام در سطح روز و مبلغ خالص گروه‌بندی می‌کند. ستون‌های قدیمی حفظ شده‌اند و هر توافق پرداخت و مبلغ نهایی در ستون مستقل آمده است؛
        ۱۷ فیلد PriceList، ۳۱ فیلد PriceListItem و ۲۵ فیلد PriceListResultRow نیز مستقل نمایش داده می‌شوند.
        شناسه‌های داخلی و شماره تجاری هنگام ثبت تولید می‌شوند؛ مقدارهای ثابت و NULL مطابق کوئری V6 نمایش داده شده‌اند.
    </div>
    <?php if ($canRegister): ?>
    <form method="post" action="/pricing/public/rahkaran/registration/register">
        <input type="hidden" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
    <?php endif; ?>
    <div class="table-responsive" style="max-height:75vh; overflow:auto;">
        <table class="table table-sm table-striped table-hover align-middle text-nowrap">
            <thead class="table-light">
                <tr>
                    <th colspan="8">اطلاعات فعلی Pricing (بدون حذف ستون‌های قبلی)</th>
                    <?php if ($maxAgreements): ?><th colspan="<?= $maxAgreements * 2 ?>">توافق‌های پرداخت — هر توافق و مبلغ در ستون مستقل</th><?php endif; ?>
                    <th colspan="<?= count($priceListFields) ?>">SLS3.PriceList — ۱۷ فیلد INSERT</th>
                    <th colspan="<?= count($priceListItemFields) ?>">SLS3.PriceListItem — ۳۱ فیلد INSERT</th>
                    <th colspan="<?= count($priceListResultFields) * $maxAgreements ?>">SLS3.PriceListResultRow — ۲۵ فیلد مستقل برای هر توافق پرداخت</th>
                </tr>
                <tr>
                    <th>انتخاب</th><th>نوع</th><th>کد کالا</th><th>نام کالا</th><th>تاریخ استعلام</th><th>واحد راهکاران</th><th>شناسه‌های رصد</th><th>تعداد توافق</th>
                    <?php for ($i=0; $i<$maxAgreements; $i++): ?>
                        <th>توافق پرداخت <?= $i+1 ?></th><th>قیمت نهایی <?= $i+1 ?></th>
                    <?php endfor; ?>
                    <?php foreach ($priceListFields as $field): ?><th><?= Security::e($field) ?></th><?php endforeach; ?>
                    <?php foreach ($priceListItemFields as $field): ?><th><?= Security::e($field) ?></th><?php endforeach; ?>
                    <?php for ($i=0; $i<$maxAgreements; $i++): foreach ($priceListResultFields as $field): ?><th><?= Security::e($field) ?> — توافق <?= $i+1 ?></th><?php endforeach; endfor; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><input class="form-check-input" type="checkbox" name="group_keys[]" value="<?= Security::e(implode(',', array_column($item['rows'], 'id'))) ?>" aria-label="انتخاب گروه <?= Security::e($item['code']) ?>" <?= ($canRegister && $connectionStatus) ? '' : 'disabled' ?>></td>
                    <td><span class="badge text-bg-<?= $item['type'] === 'queue' ? 'success' : ($item['type'] === 'bulk' ? 'primary' : 'secondary') ?>"><?= Security::e($item['type_title']) ?></span></td>
                    <td><?= Security::e($item['code']) ?></td>
                    <td><?= Security::e($item['name'] ?: 'نام کالا در دیتابیس آزمایشی پیدا نشد') ?></td>
                    <td><?= Security::e($item['date_jalali']) ?></td>
                    <td><?= Security::e($item['unit']) ?></td>
                    <td><?= Security::e(implode('، ', array_column($item['rows'], 'id'))) ?></td>
                    <td><?= (int) $item['record_count'] ?></td>
                    <?php for ($i=0; $i<$maxAgreements; $i++): $agreementRow=$item['rows'][$i] ?? null; ?>
                        <td><?= $agreementRow ? Security::e($agreementRow['agreement']) : '—' ?></td>
                        <td><?= $agreementRow ? number_format((float)$agreementRow['net'], 2) : '—' ?></td>
                    <?php endfor; ?>
                    <?php foreach ($priceListFields as $field): ?>
                        <td><?php
                            $value = match ($field) {
                                'PriceListID','Number' => 'هنگام ثبت — الگوریتم V6 تست',
                                'ConfirmationDate','EndDate','FeeMapperPolicyRef','FeePolicyRef' => 'NULL',
                                'CreationDate','LastModificationDate' => $item['date'],
                                'Creator','LastModifier' => '231',
                                'CurrencyRef' => '1',
                                'PriceListParametersRef' => '2',
                                'PriceListType' => '1',
                                'SalesDocumentType' => '2',
                                'StartDate' => $item['date'],
                                'State' => '1',
                                'Title' => 'Pricing-AUTO-TEST-{Number}',
                                default => '—',
                            };
                            echo Security::e($value);
                        ?></td>
                    <?php endforeach; ?>
                    <?php foreach ($priceListItemFields as $field): ?>
                        <td><?php
                            $value = match ($field) {
                                'PriceListItemID','PriceListRef' => 'هنگام ثبت',
                                'AdditionTolerance','ReductionTolerance' => '0',
                                'BatchRef','PackageRef','PartTrackingFactorRef1','PartTrackingFactorRef2',
                                'PartTrackingFactorRef3','PartTrackingFactorRef4','PartTrackingFactorRef5',
                                'ProductGroupRef','Quantity','TrackingFactor1','TrackingFactor2',
                                'TrackingFactor3','TrackingFactor4','TrackingFactor5',
                                'TrackingFactorInputMode1','TrackingFactorInputMode2','TrackingFactorInputMode3',
                                'TrackingFactorInputMode4','TrackingFactorInputMode5','TrackingFactorValue','Weight' => 'NULL',
                                'CurrencyRef','Definitiveness' => '1',
                                'Fee' => number_format((float)($item['net_group'] ?? 0), 2),
                                'ProductRef' => (int)($item['product_id'] ?? 0) ?: '—',
                                'ProductUnitRef' => (int)($item['product_unit_ref'] ?? 0) ?: '—',
                                'RowNumber' => '1',
                                default => '—',
                            };
                            echo Security::e($value);
                        ?></td>
                    <?php endforeach; ?>
                    <?php for ($i=0; $i<$maxAgreements; $i++): $agreementRow=$item['rows'][$i] ?? null; foreach ($priceListResultFields as $field): ?>
                        <td><?php
                            $value = match ($field) {
                                'PriceListResultRowID','PriceListRef' => $agreementRow ? 'هنگام ثبت' : '—',
                                'PaymentAgreementRef' => $agreementRow ? (int)$agreementRow['agreement_id'] : '—',
                                default => $agreementRow ? 'NULL' : '—',
                            };
                            echo Security::e($value);
                        ?></td>
                    <?php endforeach; endfor; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($canRegister): ?>
        <div class="d-flex justify-content-end mt-3">
            <button type="submit" class="btn btn-primary" <?= $connectionStatus ? '' : 'disabled' ?>>
                <?= $connectionStatus ? 'ثبت گروه‌های انتخاب‌شده در دیتابیس تست راهکاران' : 'اتصال به دیتابیس تست برقرار نیست' ?>
            </button>
        </div>
    </form>
    <?php else: ?>
        <div class="alert alert-warning mt-3">برای ثبت در دیتابیس تست، دسترسی «ثبت پیش‌نویس در دیتابیس تست راهکاران» لازم است.</div>
    <?php endif; ?>
<?php endif; ?>
