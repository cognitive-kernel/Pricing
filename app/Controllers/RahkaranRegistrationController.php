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

        $selectedIds = [];
        foreach ($submittedGroups as $groupValue) {
            foreach (explode(',', (string)$groupValue) as $rawId) {
                $id = filter_var(trim($rawId), FILTER_VALIDATE_INT);
                if ($id !== false && $id > 0) {
                    $selectedIds[] = (int)$id;
                }
            }
        }
        $selectedIds = array_values(array_unique($selectedIds));
        sort($selectedIds);
        if (!$selectedIds) {
            Security::redirect('/rahkaran/registration?registration_error=no_selection');
        }

        $pricing = Database::connection();
        $rahkaran = RahkaranRegistrationService::instance();
        $registeredCount = 0;

        try {
            // Validate that every explicitly selected row is still the latest approved agreement.
            $selectedRows = [];
            foreach (array_chunk($selectedIds, 1500) as $idBatch) {
                $idMarks = implode(',', array_fill(0, count($idBatch), '?'));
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
                $statement = $pricing->prepare($latestSql);
                $statement->execute($idBatch);
                $selectedRows = array_merge($selectedRows, $statement->fetchAll(\\PDO::FETCH_ASSOC));
            }

            $foundIds = array_map(static fn(array $row): int => (int)$row['PriceMonitorID'], $selectedRows);
            sort($foundIds);
            if ($foundIds !== $selectedIds) {
                throw new \\RuntimeException('بعض ردیف‌های انتخاب‌شده دیگر آخرین توافق تأییدشده نیستند؛ صفحه را تازه‌سازی و دوباره انتخاب کنید.');
            }

            // Selecting a product means examining ALL its latest approved payment agreements.
            // This deliberately ignores the page search filter and individual agreement checkbox IDs.
            $selectedCodes = array_values(array_unique(array_filter(array_map(
                static fn(array $row): string => trim((string)$row['ProductCode']),
                $selectedRows
            ))));
            $selectedRows = [];
            foreach (array_chunk($selectedCodes, 1000) as $codeBatch) {
                $codeMarks = implode(',', array_fill(0, count($codeBatch), '?'));
                $latestProductSql = "WITH ranked_prices AS (
                    SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.PaymentAgreementID,
                           m.netamount,m.Approved,
                           ROW_NUMBER() OVER (
                               PARTITION BY m.ProductCode,m.PaymentAgreementID
                               ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC
                           ) AS agreement_row_number
                    FROM dbo.ProductPriceMonitor AS m
                    WHERE m.ProductCode IN ($codeMarks)
                )
                SELECT PriceMonitorID,ProductCode,InquiryDate,PaymentAgreementID,netamount
                FROM ranked_prices
                WHERE agreement_row_number=1 AND ISNULL(Approved,0)=1";
                $statement = $pricing->prepare($latestProductSql);
                $statement->execute($codeBatch);
                $selectedRows = array_merge($selectedRows, $statement->fetchAll(\\PDO::FETCH_ASSOC));
            }

            // Duplicate checks and grouping cover every discovered agreement for selected products.
            $pairs = [];
            foreach ($selectedRows as $row) {
                $code = trim((string)($row['ProductCode'] ?? ''));
                $date = RahkaranRegistrationService::dateTimeString($row['InquiryDate'] ?? '');
                $agreementId = (int)($row['PaymentAgreementID'] ?? 0);
                if ($code === '' || !RahkaranRegistrationService::isValidDateTimeString($date)
                    || $agreementId <= 0 || !is_numeric($row['netamount'] ?? null)) {
                    throw new \RuntimeException('یکی از توافق‌های انتخاب‌شده دارای کد کالا، تاریخ، مبلغ یا شناسه توافق نامعتبر است.');
                }
                $pairs[] = ['code' => $code, 'date' => $date, 'agreement_id' => $agreementId];
            }

            $registeredKeys = [];
            foreach (array_chunk($pairs, 400) as $pairBatch) {
                $registeredKeys += $rahkaran->registeredProductAgreementKeys($pairBatch);
            }

            // Group selected, still-unregistered agreements only.
            // Same product + inquiry day + net fee => one PriceList header.
            $groups = [];
            foreach ($selectedRows as $row) {
                $code = trim((string)$row['ProductCode']);
                $date = RahkaranRegistrationService::dateTimeString($row['InquiryDate']);
                $day = substr($date, 0, 10);
                $minute = substr($date, 0, 16);
                $agreementId = (int)$row['PaymentAgreementID'];
                $registeredKey = $code . '|' . $day . '|' . $agreementId;
                if (isset($registeredKeys[$registeredKey])) {
                    continue;
                }

                $fee = (float)$row['netamount'];
                if (!is_finite($fee) || $fee <= 0) {
                    throw new \RuntimeException('مبلغ خالص یکی از توافق‌های انتخاب‌شده معتبر نیست.');
                }
                $feeSql = number_format($fee, 6, '.', '');
                $groupKey = $code . '|' . $day . '|' . $feeSql;

                if (!isset($groups[$groupKey])) {
                    $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
                    if (!$startDate) {
                        throw new \RuntimeException('تبدیل روز استعلام به تاریخ میلادی ناموفق بود.');
                    }
                    $groups[$groupKey] = [
                        'code' => $code,
                        'date' => $startDate->format('Y-m-d 00:00:00'),
                        'fee' => $fee,
                        'agreements' => [],
                    ];
                }
                $groups[$groupKey]['agreements'][] = $agreementId;
            }

            if (!$groups) {
                Security::redirect('/rahkaran/registration?registered=0&registration_error=already_registered');
            }

            $codes = array_values(array_unique(array_map(
                static fn(array $group): string => $group['code'],
                $groups
            )));
            $products = [];
            foreach (array_chunk($codes, 1000) as $codeBatch) {
                $products += $rahkaran->productDetailsByCodes($codeBatch);
            }

            foreach ($groups as $group) {
                $product = $products[$group['code']] ?? null;
                if (!$product || (int)($product['ProductID'] ?? 0) <= 0
                    || (int)($product['ProductUnitRef'] ?? 0) <= 0) {
                    throw new \RuntimeException('کالا یا واحد پایه آن در راهکاران پیدا نشد: ' . $group['code']);
                }

                $agreementIds = array_values(array_unique($group['agreements']));
                sort($agreementIds);
                $result = $rahkaran->registerDraftGroup(
                    $group['code'],
                    (int)$product['ProductUnitRef'],
                    $group['fee'],
                    $agreementIds,
                    $group['date']
                );
                if ((int)($result['State'] ?? 0) !== 1) {
                    throw new \RuntimeException('ثبت پیش‌نویس تأیید نشد: ' . $group['code']);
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

                $day = substr($date, 0, 10);
                $minute = substr($date, 0, 16);
                $agreementId = (int) ($row['PaymentAgreementID'] ?? 0);
                $key = $code . '|' . $day . '|' . $agreementId;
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

                // Each product + inquiry day may have multiple price groups.
                // Payment agreements are grouped only when their final net amount matches.
                $netAmount = (string) ($row['netamount'] ?? '0');
                $netNumeric = (float) $netAmount;
                $priceGroupKey = number_format($netNumeric, 6, '.', '');
                // Payment agreements stay separate in the table; equal product/date/fee rows
                // form one registration group and create separate ResultRows under one header.
                $groupKey = $code . '|' . $day . '|net:' . $priceGroupKey;

                if (!isset($items[$groupKey])) {
                    $items[$groupKey] = [
                        'key' => $groupKey,
                        'type' => $isQueue ? 'queue' : ($isBulk ? 'bulk' : 'list'),
                        'type_title' => $isQueue ? 'Queue' : ($isBulk ? 'Bulk' : 'List'),
                        'code' => $code,
                        'name' => (string) ($product['Name'] ?? ''),
                        'product_id' => (int) ($product['ProductID'] ?? 0),
                        'date' => $day . ' 00:00:00',
                        'date_jalali' => Jalali::fromGregorian($day),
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
