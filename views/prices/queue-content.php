<?php use App\Core\Security; use App\Support\Jalali; $todayJalali = Jalali::fromGregorian(date('Y-m-d')); ?>
<div class="mb-3"><h4 class="mb-1">لیستی</h4></div>
<div class="card card-body mb-3">
    <label for="list-selection" class="form-label">انتخاب لیست</label>
    <form method="post" action="/pricing/public/prices/queue/select" data-auto-submit-on-change>
        <input type="hidden" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
        <select id="list-selection" name="code" class="form-select" data-searchable-loaded-select data-search-placeholder="جستجوی نام لیست...">
            <option value="">یک لیست انتخاب کنید</option>
            <?php foreach ($lists as $list): ?>
                <option value="<?= Security::e((string) $list['EntityGroupID']) ?>" <?= $selectedCode === trim((string) $list['EntityGroupID']) ? 'selected' : '' ?>><?= Security::e($list['Name']) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-primary mt-2">نمایش اقلام</button></noscript>
    </form>
</div>

<?php if (!empty($savedCount)): ?><div class="alert alert-success mt-3"><?= (int) $savedCount ?> کالا ثبت شد.</div><?php endif; ?>
<?php if (!empty($loadError)): ?>
    <div class="alert alert-danger mt-3"><?= Security::e($loadError) ?></div>
<?php endif; ?>

<?php if ($selectedCode !== ''): ?>
    <div class="card card-body mb-3">
        <form method="post" action="/pricing/public/prices/queue/source-filter" class="row g-2 align-items-end">
            <input type="hidden" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
            <input type="hidden" name="list_code" value="<?= Security::e($selectedCode) ?>">
            <div class="col-md-6">
                <label class="form-label">توافق پرداخت مبنا (ثبت قبلی)</label>
                <div id="queue-source-payment-agreement-options" class="dropdown payment-agreement-list payment-agreement-dropdown" data-bs-auto-close="outside">
                    <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start payment-agreement-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="payment-agreement-summary">انتخاب توافق پرداخت مبنا</span>
                    </button>
                    <div class="dropdown-menu w-100 p-2 payment-agreement-menu" style="max-height:260px;overflow-y:auto" role="group" aria-label="انتخاب توافق‌های پرداخت مبنا">
                        <?php foreach (($paymentAgreements ?? []) as $agreement): ?>
                            <?php $agreementId = (int) $agreement['PaymentAgreementID']; ?>
                            <div class="form-check">
                                <input class="form-check-input queue-source-payment-agreement-option" type="checkbox" name="source_payment_agreement_ids[]" id="queue-source-payment-agreement-<?= $agreementId ?>" value="<?= $agreementId ?>" <?= in_array($agreementId, $sourcePaymentAgreementIds ?? [], true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="queue-source-payment-agreement-<?= $agreementId ?>"><?= Security::e((string) $agreement['Title']) ?></label>
                            </div>
                        <?php endforeach; ?>
                        <?php if (empty($paymentAgreements)): ?><span class="text-muted">توافق پرداختی در دسترس نیست.</span><?php endif; ?>
                    </div>
                </div>
                <div class="form-text">می‌توانید یک یا چند توافق را انتخاب کنید. کالاهایی نمایش داده می‌شوند که برای حداقل یکی از توافق‌های انتخاب‌شده سابقه ثبت داشته باشند. بدون انتخاب، آخرین قیمت از همه توافق‌ها مبنا خواهد بود.</div>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-outline-primary">اعمال فیلتر</button>
            </div>
        </form>
    </div>

    <form method="post" action="/pricing/public/prices/queue-save" id="queue-price-form">
        <input type="hidden" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
        <input type="hidden" name="list_code" value="<?= Security::e($selectedCode) ?>">
        <input type="hidden" name="list_name" value="<?= Security::e($selectedListName ?? '') ?>">
    <div class="card mb-3">
        <div class="card-header">تنظیم قیمت نهایی</div>
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label for="first-adjustment" class="form-label">مرحله اول</label>
                    <select id="first-adjustment" name="first_adjustment" class="form-select">
                        <option value="increase" <?= $firstAdjustment === 'increase' ? 'selected' : '' ?>>افزایش</option>
                        <option value="decrease" <?= $firstAdjustment === 'decrease' ? 'selected' : '' ?>>کاهش</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="first-value" class="form-label">درصد افزایش یا کاهش</label>
                    <input id="first-value" name="first_value" type="number" min="0" step="any" inputmode="decimal" class="form-control" value="<?= Security::e($firstValue) ?>">
                </div>
                <div class="col-md-3">
                    <label for="queue-master-inquiry-date" class="form-label">تاریخ رصد همه کالاها</label>
                    <input id="queue-master-inquiry-date" type="text" class="form-control form-control-sm jalali-date" style="max-width: 180px;" data-jalali-picker="true" autocomplete="off" inputmode="numeric" value="<?= Security::e($todayJalali) ?>" aria-describedby="queue-master-date-help">
                </div>
                <div class="w-100"></div>
                <div class="col-md-6">
                    <label class="form-label">توافق پرداخت</label>
                    <div id="queue-payment-agreement-options" class="dropdown payment-agreement-list payment-agreement-dropdown" data-bs-auto-close="outside">
                        <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start payment-agreement-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <span class="payment-agreement-summary">انتخاب توافق پرداخت</span>
                        </button>
                        <div class="dropdown-menu w-100 p-2 payment-agreement-menu" style="max-height:260px;overflow-y:auto" role="group" aria-label="انتخاب توافق‌های پرداخت">
                            <?php foreach (($paymentAgreements ?? []) as $agreement): ?>
                                <?php $agreementId = (int) $agreement['PaymentAgreementID']; ?>
                                <div class="form-check">
                                    <input class="form-check-input queue-payment-agreement-option" type="checkbox"
                                           name="payment_agreement_ids[]" id="queue-payment-agreement-<?= $agreementId ?>"
                                           value="<?= $agreementId ?>">
                                    <label class="form-check-label" for="queue-payment-agreement-<?= $agreementId ?>">
                                        <?= Security::e((string) $agreement['Title']) ?>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                            <?php if (empty($paymentAgreements)): ?>
                                <span class="text-muted">توافق پرداختی در دسترس نیست.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="form-text">یک یا چند توافق پرداخت را انتخاب کنید؛ ثبت برای هر توافق انتخاب‌شده انجام می‌شود.</div>
                </div>
                <div class="col-md-3">
                    <label for="second-adjustment" class="form-label">مرحله دوم</label>
                    <select id="second-adjustment" class="form-select">
                        <option value="increase" <?= $secondAdjustment === 'increase' ? 'selected' : '' ?>>افزایش</option>
                        <option value="decrease" <?= $secondAdjustment === 'decrease' ? 'selected' : '' ?>>کاهش</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="second-value" class="form-label">درصد افزایش یا کاهش</label>
                    <input id="second-value" name="second_value" type="number" min="0" step="any" inputmode="decimal" class="form-control" value="<?= Security::e($secondValue) ?>">
                </div>
                <div class="col-md-6">
                    <div class="small text-muted">ثبت فقط برای کالاهای انتخاب‌شده انجام می‌شود.</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">اقلام لیست انتخاب‌شده</div>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle mb-0" id="queue-items-table">
                <thead>
                    <tr>
                        <th><input type="checkbox" id="queue-select-all" aria-label="انتخاب همه کالاها" title="انتخاب همه کالاها"></th>
                        <th>کد کالا</th><th>نام کالا</th><th>علامت کالا</th><th>کارشناس</th><th>تاریخ رصد</th><th>منبع</th><th>قیمت</th><th>منبع قیمت</th><th>درصد تخفیف</th><th>قیمت ناخالص</th><th>عملیات</th><th>مبلغ نهایی</th><th>واحد</th><th>توافق پرداخت</th><th>تاریخ ایجاد</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$members): ?>
                    <tr><td colspan="16" class="text-center">موردی برای نمایش وجود ندارد.</td></tr>
                <?php else: foreach ($members as $member): ?>
                    <tr class="queue-price-row" data-base-price="<?= ($member['latest_price'] ?? null) !== null ? Security::e((string) $member['latest_price']) : '' ?>" data-product-code="<?= Security::e((string) ($member['code'] ?? '')) ?>">
                        <td>
                            <input type="checkbox" class="queue-item-select" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][selected]" value="1" aria-label="انتخاب کالا <?= Security::e((string) ($member['code'] ?? '')) ?>">
                            <input type="hidden" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][has_base_price]" value="<?= ($member['latest_price'] ?? null) !== null && (float) $member['latest_price'] > 0 ? '1' : '0' ?>">
                            <input type="hidden" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][based_on_price_monitor_id]" value="<?= (int) ($member['latest_price_monitor_id'] ?? 0) ?>">
                        </td>
                        <td><?= Security::e((string) ($member['code'] ?? '')) ?></td>
                        <td><?= Security::e((string) ($member['name'] ?? '')) ?></td>
                        <td><?= Security::e((string) ($member['secondcode'] ?? '')) ?></td>
                        <td><?= Security::e((string) ($member['expert'] ?? '')) ?></td>
                        <td><input class="form-control jalali-date" data-jalali-picker="true" autocomplete="off" inputmode="numeric" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][inquiry_date]" value="<?= Security::e($todayJalali) ?>" required></td>
                        <td><?= Security::e((string) ($selectedListName ?? '')) ?></td>
                        <td><input class="form-control queue-saved-price price-format" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][price]" value="<?= ($member['latest_price'] ?? null) !== null ? Security::e((string) $member['latest_price']) : '' ?>" inputmode="decimal"></td>
                        <td><?= Security::e((string) ($member['latest_price_source'] ?? '')) ?: '—' ?></td>
                        <td><input class="form-control queue-discount" type="number" min="0" max="100" step="0.01" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][discount_percent]" value="0"></td>
                        <td class="queue-gross-price">—</td>
                        <td><select class="form-select queue-operation" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][operation]"><option value="1">جمع</option><option value="0">منها</option></select></td>
                        <td class="queue-final-price fw-bold">—<input type="hidden" class="queue-agreement-percent" name="items[<?= Security::e((string) ($member['code'] ?? '')) ?>][agreement_percent]" value="0"></td>
                        <td><?= Security::e((string) ($member['unit_name'] ?? '')) ?: (int) ($member['unit_id'] ?? 0) ?></td>
                        <td class="queue-agreement-title">—</td>
                        <td><?= Security::e($todayJalali) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
        <div class="d-flex gap-2 p-3"><button type="submit" class="btn btn-primary">ثبت</button><a href="/pricing/public/prices/list" class="btn btn-secondary">انصراف</a></div>
    <div id="queue-save-message" class="px-3 pb-3" role="alert" aria-live="polite"></div>
    </form>
<?php endif; ?>