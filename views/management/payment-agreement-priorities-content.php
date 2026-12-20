<?php use App\Core\Security; ?>
<section class="container py-3">
    <div class="mb-4">
        <h1 class="h3 mb-2">اولویت توافق‌های پرداخت</h1>
        <p class="text-muted mb-0">شماره کمتر نشان‌دهنده اولویت بالاتر است.</p>
    </div>

    <div class="card shadow-sm border-0 mb-4">
        <div class="card-body">
            <h2 class="h5 mb-3">ثبت توافق پرداخت</h2>
            <form method="post" action="/pricing/public/admin/payment-agreement-priorities" class="row g-3 align-items-end">
                <input type="hidden" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
                <div class="col-12 col-md-7">
                    <label class="form-label" for="payment_agreement_name">نام توافق پرداخت</label>
                    <input id="payment_agreement_name" name="payment_agreement_name" class="form-control" maxlength="255" required>
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label" for="priority">شماره اولویت</label>
                    <input id="priority" name="priority" type="number" min="1" step="1" class="form-control" required>
                </div>
                <div class="col-12 col-md-2">
                    <button class="btn btn-primary w-100" type="submit">ثبت</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-body">
            <h2 class="h5 mb-3">فهرست ترتیب اولویت‌ها</h2>
            <?php if (!$rows): ?>
                <div class="alert alert-info mb-0">هنوز توافق پرداختی ثبت نشده است.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">ID</th>
                                <th scope="col">نام توافق پرداخت</th>
                                <th scope="col" style="width: 150px;">شماره اولویت</th>
                                <th scope="col" style="width: 110px;">عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?= (int) $row['ID'] ?></td>
                                    <td colspan="3">
                                        <form method="post" action="/pricing/public/admin/payment-agreement-priorities/<?= (int) $row['ID'] ?>" class="row g-2 align-items-center">
                                            <input type="hidden" name="_csrf" value="<?= Security::e(Security::csrf()) ?>">
                                            <div class="col">
                                                <input name="payment_agreement_name" value="<?= Security::e($row['PaymentAgreementName']) ?>" maxlength="255" class="form-control" required aria-label="نام توافق پرداخت">
                                            </div>
                                            <div class="col-auto" style="width: 170px;">
                                                <input name="priority" type="number" min="1" step="1" value="<?= (int) $row['Priority'] ?>" class="form-control" required aria-label="شماره اولویت">
                                            </div>
                                            <div class="col-auto">
                                                <button class="btn btn-outline-primary" type="submit">ذخیره</button>
                                            </div>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>
