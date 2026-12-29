<?php use App\Core\Security; use App\Support\Jalali; $todayJalali = Jalali::fromGregorian(date('Y-m-d')); ?>
<h4 class="mb-3">شرکتی</h4>
<div class="card card-body">
    <label for="company-list" class="form-label">انتخاب شرکت</label>
    <form method="post" action="/pricing/public/products/bulk/select" data-auto-submit-on-change>
        <input type="hidden" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
        <select id="company-list" name="code" class="form-select" data-searchable-loaded-select data-search-placeholder="جستجوی نام شرکت...">
            <option value="">یک شرکت انتخاب کنید</option>
            <?php foreach ($companies as $company): ?>
                <option value="<?= Security::e((string) $company['EntityGroupID']) ?>" <?= $selectedCode === trim((string) $company['EntityGroupID']) ? 'selected' : '' ?>><?= Security::e($company['Name']) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-primary mt-2">نمایش اقلام</button></noscript>
    </form>
</div>
<?php if (!empty($loadError)): ?><div class="alert alert-danger mt-3"><?= Security::e($loadError) ?></div><?php endif; ?>
<?php if ($selectedCode !== ''): ?>
    <div class="card mt-3">
        <div class="card-header">اقلام شرکت انتخاب‌شده</div>
        <div class="p-3 pb-0">
            <label for="company-items-search" class="form-label">جستجو در اقلام بارگذاری‌شده</label>
            <input type="search" id="company-items-search" class="form-control" placeholder="جستجو بر اساس کد، نام یا واحد..." autocomplete="off">
            <div class="form-text" id="company-items-search-count" aria-live="polite"></div>
        </div>
        <form id="company-bulk-price-form" method="post" action="/pricing/public/products/bulk-save-row">
            <input type="hidden" id="company-row-csrf" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
            <input type="hidden" id="company-row-code" name="company_code" value="<?= Security::e($selectedCode) ?>">
            <div class="p-3 border-bottom">
                <label class="form-label">توافق پرداخت</label>
                <div id="company-payment-agreement-options" class="dropdown payment-agreement-list payment-agreement-dropdown" data-bs-auto-close="outside">
                    <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start payment-agreement-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="payment-agreement-summary">انتخاب توافق پرداخت</span>
                    </button>
                    <div class="dropdown-menu w-100 p-2 payment-agreement-menu" style="max-height:260px;overflow-y:auto" role="group" aria-label="انتخاب توافق‌های پرداخت">
                        <?php foreach (($paymentAgreements ?? []) as $agreement): ?>
                            <?php $agreementId = (int) $agreement['PaymentAgreementID']; ?>
                            <div class="form-check">
                                <input class="form-check-input company-payment-agreement-option" type="checkbox" name="payment_agreement_ids[]" id="company-payment-agreement-<?= $agreementId ?>" value="<?= $agreementId ?>">
                                <label class="form-check-label" for="company-payment-agreement-<?= $agreementId ?>"><?= Security::e((string) $agreement['Title']) ?></label>
                            </div>
                        <?php endforeach; ?>
                        <?php if (empty($paymentAgreements)): ?><span class="text-muted small">توافقی موجود نیست.</span><?php endif; ?>
                    </div>
                </div>
                <div class="form-text">یک یا چند توافق پرداخت انتخاب کنید؛ ثبت برای تمام کالاهای تیک‌خورده انجام می‌شود.</div>
            </div>
            <div class="table-responsive">
                <table class="table table-striped table-hover align-middle mb-0" id="company-items-table">
                    <thead><tr>
                        <th><input type="checkbox" id="company-select-all" aria-label="انتخاب همه کالاها" title="انتخاب همه کالاها"></th>
                        <th>کد</th><th>نام</th><th>علامت کالا</th><th>کارشناس</th><th>تاریخ رصد</th><th>منبع</th><th>واحد</th><th>آخرین قیمت نقدی راهکاران</th><th>مبلغ نهایی</th>
                    </tr></thead>
                    <tbody>
                    <?php if (!$members): ?>
                        <tr><td colspan="10" class="text-center">موردی برای نمایش وجود ندارد.</td></tr>
                    <?php else: foreach ($members as $member): ?>
                        <tr class="company-item-row" data-product-code="<?= Security::e((string) ($member['code'] ?? '')) ?>">
                            <td><input type="checkbox" class="company-item-select" value="1" aria-label="انتخاب کالا <?= Security::e((string) ($member['code'] ?? '')) ?>"></td>
                            <td><?= Security::e((string) ($member['code'] ?? '')) ?></td>
                            <td><?= Security::e((string) ($member['name'] ?? '')) ?></td>
                            <td><?= Security::e((string) ($member['secondcode'] ?? '')) ?></td>
                            <td><?= Security::e((string) ($member['expert'] ?? '')) ?></td>
                            <td><input class="form-control form-control-sm" value="<?= Security::e($todayJalali) ?>" readonly aria-label="تاریخ رصد"></td>
                            <td class="company-source"><?= Security::e($selectedCompanyName ?? '') ?></td>
                            <td><?= Security::e((string) ($member['unit_name'] ?? '')) ?: '—' ?></td>
                            <?php $cashPrice = $member['latest_cash_price'] ?? null; $cashPriceNumber = is_numeric($cashPrice) ? (float) $cashPrice : null; ?>
                            <td class="text-nowrap"><?= $cashPriceNumber === null ? '—' : Security::e($cashPriceNumber == (int) $cashPriceNumber ? number_format($cashPriceNumber, 0, '.', ',') : rtrim(rtrim(number_format($cashPriceNumber, 2, '.', ','), '0'), '.')) ?></td>
                            <td><input type="text" inputmode="decimal" class="form-control form-control-sm company-final-price price-format-live" placeholder="مبلغ نهایی" aria-label="مبلغ نهایی"></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="d-flex gap-2 justify-content-end p-3 border-top">
                <button type="submit" id="company-bulk-save" class="btn btn-primary">ثبت</button>
                <a href="/Pricing/public/prices" class="btn btn-secondary">انصراف</a>
            </div>
            <div class="px-3 pb-3"><div id="company-bulk-message" class="small" role="status" aria-live="polite"></div></div>
        </form>
    </div>
<?php endif; ?>
