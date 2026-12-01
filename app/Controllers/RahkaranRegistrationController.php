<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Core\Security;
use App\Services\PermissionService;
use App\Services\RahkaranRegistrationService;
use App\Support\Jalali;
use DateTimeImmutable;

final class RahkaranRegistrationController
{
    public function register(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'rahkaran.registration.create');
        Security::verifyCsrf();

        $submittedGroups = $_POST['group_keys'] ?? [];
        if (!is_array($submittedGroups) || !$submittedGroups) {
            Security::redirect('/rahkaran/registration?registration_error=no_selection');
        }

        $pricing = Database::connection();
        $rahkaran = RahkaranRegistrationService::instance();
        $registeredCount = 0;

        try {
            foreach ($submittedGroups as $groupValue) {
                $ids = array_values(array_unique(array_filter(
                    array_map(
                        static fn($id): int => (int) $id,
                        explode(',', (string) $groupValue)
                    ),
                    static fn(int $id): bool => $id > 0
                )));
                sort($ids);
                if (!$ids) {
                    throw new \RuntimeException('گروه انتخاب‌شده شناسه معتبر ندارد.');
                }

                $idMarks = implode(',', array_fill(0, count($ids), '?'));
                $latestSql = "WITH ranked_prices AS (
                    SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.PaymentAgreementID,
                           m.netamount,m.Approved,
                           ROW_NUMBER() OVER (
                               PARTITION BY m.ProductCode,m.PaymentAgreementID
                               ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC
                           ) AS agreement_row_number
                    FROM dbo.ProductPriceMonitor AS m
                )
                SELECT PriceMonitorID,ProductCode,InquiryDate,PaymentAgreementID,netamount
                FROM ranked_prices
                WHERE agreement_row_number=1 AND ISNULL(Approved,0)=1
                  AND PriceMonitorID IN ($idMarks)";
                $selectedStatement = $pricing->prepare($latestSql);
                $selectedStatement->execute($ids);
                $selectedRows = $selectedStatement->fetchAll(\PDO::FETCH_ASSOC);
                $selectedIds = array_map(static fn(array $r): int => (int)$r['PriceMonitorID'], $selectedRows);
                sort($selectedIds);
                if ($selectedIds !== $ids || count($selectedRows) !== count($ids)) {
                    throw new \RuntimeException('داده گروه تغییر کرده یا دیگر آخرین ردیف تأییدشده نیست.');
                }

                $first = $selectedRows[0];
                $code = trim((string)($first['ProductCode'] ?? ''));
                $date = RahkaranRegistrationService::dateTimeString($first['InquiryDate'] ?? '');
                if ($code === '' || $date === '' || $first['netamount'] === null) {
                    throw new \RuntimeException('کد کالا، تاریخ یا مبلغ نهایی معتبر نیست.');
                }
                $minute = substr($date, 0, 16);
                if (!RahkaranRegistrationService::isValidDateTimeString($date)) {
                    throw new \RuntimeException(
                        'تاریخ استعلام نامعتبر است. مقدار دریافتی: ' . ($date !== '' ? $date : '[خالی]')
                    );
                }
                $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $minute);
                if (!$start) {
                    throw new \RuntimeException('تبدیل دقیقه استعلام به تاریخ میلادی ناموفق بود.');
                }
                $startDate = $start->format('Y-m-d H:i:00');
                $endDate = $start->modify('+1 minute')->format('Y-m-d H:i:s');
                $fee = (float)$first['netamount'];
                $feeSql = number_format($fee, 6, '.', '');

                foreach ($selectedRows as $sourceRow) {
                    $rowDate = RahkaranRegistrationService::dateTimeString($sourceRow['InquiryDate'] ?? '');
                    if (trim((string)$sourceRow['ProductCode']) !== $code
                        || substr($rowDate, 0, 16) !== $minute
                        || number_format((float)$sourceRow['netamount'], 6, '.', '') !== $feeSql) {
                        throw new \RuntimeException('توافق‌های انتخاب‌شده کالا، دقیقه استعلام یا مبلغ نهایی یکسان ندارند.');
                    }
                }

                // Read the complete latest-approved set from Pricing only.
                // Rahkaran registration status is checked through its own connection below.
                $completeSql = "WITH ranked_prices AS (
                    SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.PaymentAgreementID,
                           m.netamount,m.Approved,
                           ROW_NUMBER() OVER (
                               PARTITION BY m.ProductCode,m.PaymentAgreementID
                               ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC
                           ) AS agreement_row_number
                    FROM dbo.ProductPriceMonitor AS m
                )
                SELECT PriceMonitorID,ProductCode,InquiryDate,PaymentAgreementID
                FROM ranked_prices
                WHERE agreement_row_number=1 AND ISNULL(Approved,0)=1
                  AND ProductCode=?
                  AND InquiryDate>=? AND InquiryDate<?
                  AND TRY_CONVERT(decimal(28,6),netamount)=TRY_CONVERT(decimal(28,6),?)";
                $completeStatement = $pricing->prepare($completeSql);
                $completeStatement->execute([$code, $startDate, $endDate, $feeSql]);
                $completeRows = $completeStatement->fetchAll(\PDO::FETCH_ASSOC);

                // Keep only agreements not already registered on the TEST Rahkaran database.
                $completeRegisteredKeys = $rahkaran->registeredProductAgreementKeys(array_map(
                    static fn(array $row): array => [
                        'code' => $code,
                        'date' => RahkaranRegistrationService::dateTimeString($row['InquiryDate'] ?? ''),
                        'agreement_id' => (int) $row['PaymentAgreementID'],
                    ],
                    $completeRows
                ));
                $completeRows = array_values(array_filter(
                    $completeRows,
                    static function (array $row) use ($code, $completeRegisteredKeys): bool {
                        $rowDate = RahkaranRegistrationService::dateTimeString($row['InquiryDate'] ?? '');
                        $key = $code . '|' . substr($rowDate, 0, 16) . '|' . (int) $row['PaymentAgreementID'];
                        return !isset($completeRegisteredKeys[$key]);
                    }
                ));

                $completeIds = array_map(static fn(array $r): int => (int)$r['PriceMonitorID'], $completeRows);
                sort($completeIds);
                if ($completeIds !== $ids) {
                    throw new \RuntimeException('همه توافق‌های پرداختِ ثبت‌نشده با تاریخ و مبلغ یکسان باید یکجا انتخاب شوند.');
                }

                $agreementIds = array_values(array_unique(array_map(
                    static fn(array $r): int => (int)$r['PaymentAgreementID'],
                    $completeRows
                )));
                if (!$agreementIds || in_array(0, $agreementIds, true)) {
                    throw new \RuntimeException('شناسه توافق پرداخت معتبر نیست.');
                }

                $products = $rahkaran->productDetailsByCodes([$code]);
                $product = $products[$code] ?? null;
                if (!$product || (int)($product['ProductID'] ?? 0) <= 0
                    || (int)($product['ProductUnitRef'] ?? 0) <= 0) {
                    throw new \RuntimeException('کالا یا واحد پایه آن در راهکاران پیدا نشد.');
                }

                $result = $rahkaran->registerDraftGroup(
                    $code,
                    (int)$product['ProductUnitRef'],
                    $fee,
                    $agreementIds,
                    $startDate
                );
                if ((int)($result['State'] ?? 0) !== 1) {
                    throw new \RuntimeException('ثبت پیش‌نویس تأیید نشد.');
                }
                $registeredCount++;
            }
        } catch (\Throwable $e) {
            error_log('Rahkaran V6 registration failed: ' . $e->getMessage());
            $errorCode = $registeredCount > 0 ? 'partial_failure' : 'failed';
            $errorText = $e->getMessage();
            $message = rawurlencode(function_exists('mb_substr') ? mb_substr($errorText, 0, 350) : substr($errorText, 0, 350));
            Security::redirect('/rahkaran/registration?registered=' . $registeredCount . '&registration_error=' . $errorCode . '&registration_message=' . $message);
        }

        Security::redirect('/rahkaran/registration?registered=' . $registeredCount);
    }

    public function index(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.approvals.view');

        $q = trim((string) ($_GET['q'] ?? ''));
        $pdo = Database::connection();
        $sql = "WITH ranked_prices AS (
                    SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.Source,m.Price,m.UnitID,
                           m.PaymentAgreementID,m.discountperc,m.grossprice,m.opration,m.netamount,
                           m.payagrementperc,m.BasedOnPriceMonitorID,m.CreatedDate,m.Approved,
                           ROW_NUMBER() OVER (
                               PARTITION BY m.ProductCode,m.PaymentAgreementID
                               ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC
                           ) AS agreement_row_number,
                           CASE WHEN EXISTS (
                               SELECT 1 FROM dbo.SupplierCO c
                               WHERE LTRIM(RTRIM(CONVERT(nvarchar(255),c.listname)))=LTRIM(RTRIM(m.Source))
                           ) THEN 1 ELSE 0 END AS IsCompanySource
                    FROM dbo.ProductPriceMonitor m
                ),
                latest_approved_rows AS (
                    SELECT *
                    FROM ranked_prices
                    WHERE agreement_row_number=1 AND ISNULL(Approved,0)=1
                )
                SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.Source,m.Price,m.UnitID,
                       m.PaymentAgreementID,m.discountperc,m.grossprice,m.opration,m.netamount,
                       m.payagrementperc,m.BasedOnPriceMonitorID,m.CreatedDate,m.IsCompanySource,
                       CASE WHEN m.BasedOnPriceMonitorID IS NOT NULL OR EXISTS (
                           SELECT 1
                           FROM latest_approved_rows child
                           WHERE child.BasedOnPriceMonitorID=m.PriceMonitorID
                       ) THEN 1 ELSE 0 END AS IsQueue
                FROM latest_approved_rows m";
        $params = [];
        if ($q !== '') {
            $sql .= " WHERE (CONVERT(varchar(100),m.ProductCode) LIKE :code OR m.Source LIKE :source)";
            $params['code'] = '%' . $q . '%';
            $params['source'] = '%' . $q . '%';
        }
        $sql .= ' ORDER BY m.Source,m.ProductCode,m.InquiryDate,m.PaymentAgreementID,m.PriceMonitorID';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $items = [];
        $connectionStatus = null;
        $connectionError = null;

        try {
            $rahkaran = RahkaranRegistrationService::instance();
            $connectionStatus = $rahkaran->connectionStatus();

            $codes = array_values(array_unique(array_filter(array_map(
                static fn(array $row): string => trim((string) $row['ProductCode']),
                $rows
            ))));
            $agreementIds = array_values(array_unique(array_filter(array_map(
                static fn(array $row): int => (int) ($row['PaymentAgreementID'] ?? 0),
                $rows
            ))));

            $products = $rahkaran->productDetailsByCodes($codes);
            $agreementTitles = $rahkaran->paymentAgreementTitlesByIds($agreementIds);

            $pairs = [];
            foreach ($rows as $row) {
                $code = trim((string) ($row['ProductCode'] ?? ''));
                $date = RahkaranRegistrationService::dateTimeString($row['InquiryDate'] ?? '');
                if ($code !== '' && $date !== '') {
                    $pairs[] = [
                        'code' => $code,
                        'date' => $date,
                        'agreement_id' => (int) ($row['PaymentAgreementID'] ?? 0),
                    ];
                }
            }
            $registeredKeys = $rahkaran->registeredProductAgreementKeys($pairs);

            foreach ($rows as $row) {
                $code = trim((string) ($row['ProductCode'] ?? ''));
                $date = RahkaranRegistrationService::dateTimeString($row['InquiryDate'] ?? '');
                if ($code === '' || $date === '') {
                    continue;
                }

                $minute = substr($date, 0, 16);
                $agreementId = (int) ($row['PaymentAgreementID'] ?? 0);
                $key = $code . '|' . $minute . '|' . $agreementId;
                if (isset($registeredKeys[$key])) {
                    continue;
                }
                $product = $products[$code] ?? [];
                $isQueue = (int) ($row['IsQueue'] ?? 0) === 1;
                $isBulk = !$isQueue && (int) ($row['IsCompanySource'] ?? 0) === 1;

                $dateJalali = Jalali::fromGregorian(substr($date, 0, 10));
                $time = strlen($date) >= 16 ? substr($date, 11, 5) : '';
                if ($time !== '') {
                    $dateJalali .= ' ' . $time;
                }

                // Each product + inquiry minute may have multiple price groups.
                // Payment agreements are grouped only when their final net amount matches.
                $netAmount = (string) ($row['netamount'] ?? '0');
                $netNumeric = (float) $netAmount;
                $priceGroupKey = rtrim(rtrim(sprintf('%.10F', $netNumeric), '0'), '.');
                if ($priceGroupKey === '' || $priceGroupKey === '-0') {
                    $priceGroupKey = '0';
                }
                // Payment agreements stay separate in the table; equal product/date/fee rows
                // form one registration group and create separate ResultRows under one header.
                $groupKey = $code . '|' . $minute . '|net:' . $priceGroupKey;

                if (!isset($items[$groupKey])) {
                    $items[$groupKey] = [
                        'key' => $groupKey,
                        'type' => $isQueue ? 'queue' : ($isBulk ? 'bulk' : 'list'),
                        'type_title' => $isQueue ? 'Queue' : ($isBulk ? 'Bulk' : 'List'),
                        'code' => $code,
                        'name' => (string) ($product['Name'] ?? ''),
                        'product_id' => (int) ($product['ProductID'] ?? 0),
                        'date' => $date,
                        'date_jalali' => $dateJalali,
                        'unit' => (string) ($product['UnitName'] ?? ''),
                        'product_unit_ref' => (int) ($product['ProductUnitRef'] ?? 0),
                        'net_group' => $netNumeric,
                        'rows' => [],
                    ];
                }

                $items[$groupKey]['rows'][] = [
                    'id' => (int) ($row['PriceMonitorID'] ?? 0),
                    'agreement_id' => $agreementId,
                    'agreement' => (string) ($agreementTitles[$agreementId] ?? (string) $agreementId),
                    'price' => (float) ($row['Price'] ?? 0),
                    'net' => $netNumeric,
                    'discount' => (float) ($row['discountperc'] ?? 0),
                    'agreement_percent' => (float) ($row['payagrementperc'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            error_log('Rahkaran TEST preview failed: ' . $e->getMessage());
            $connectionError = $e->getMessage();
            $items = [];
        }

        foreach ($items as &$item) {
            usort($item['rows'], static fn(array $a, array $b): int => $a['agreement_id'] <=> $b['agreement_id']);
            $item['record_count'] = count($item['rows']);
        }
        unset($item);

        $items = array_values($items);
        $canRegister = PermissionService::allows(Auth::userId(), 'rahkaran.registration.create');
        View::render('rahkaran/registration', compact(
            'items',
            'q',
            'connectionStatus',
            'connectionError',
            'canRegister'
        ));
    }
}
