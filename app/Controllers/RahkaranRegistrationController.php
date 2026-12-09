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
    public function reject(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'rahkaran.registration.create');
        Security::verifyCsrf();

        $rawIds = (string) ($_POST['reject_group'] ?? '');
        $ids = [];
        foreach (explode(',', $rawIds) as $rawId) {
            $id = filter_var(trim($rawId), FILTER_VALIDATE_INT);
            if ($id !== false && $id > 0) $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        if (!$ids || count($ids) > 1500) {
            Security::redirect('/rahkaran/registration?registration_error=reject_invalid');
        }

        $pdo = Database::connection();
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $sql = "WITH latest_approved AS (
            SELECT m.PriceMonitorID,
                   ROW_NUMBER() OVER (
                       PARTITION BY m.ProductCode,m.PaymentAgreementID
                       ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC
                   ) AS agreement_row_number
            FROM dbo.ProductPriceMonitor AS m
            WHERE ISNULL(m.Approved,0)=1
        )
        SELECT PriceMonitorID FROM latest_approved
        WHERE agreement_row_number=1 AND PriceMonitorID IN ($marks)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids);
        $foundIds = array_map(
            static fn(array $row): int => (int) $row['PriceMonitorID'],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
        sort($foundIds);
        if ($foundIds !== $ids) {
            Security::redirect('/rahkaran/registration?registration_error=reject_stale');
        }

        Database::transaction(static function (\PDO $transaction) use ($ids): void {
            $insert = $transaction->prepare(
                "IF NOT EXISTS (
                    SELECT 1 FROM dbo.rahkaran_registration_rejections WHERE price_monitor_id = ?
                )
                INSERT INTO dbo.rahkaran_registration_rejections
                    (price_monitor_id, rejected_by, rejected_at)
                VALUES (?, ?, SYSDATETIME())"
            );
            foreach ($ids as $id) $insert->execute([$id, $id, Auth::userId()]);
        });

        Security::redirect('/rahkaran/registration?rejected=' . count($ids));
    }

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
            foreach (array_chunk($selectedIds, 1500) as $idBatch) {
                $rejectedCheck = $pricing->prepare(
                    'SELECT COUNT_BIG(*) FROM dbo.rahkaran_registration_rejections WHERE price_monitor_id IN ('
                    . implode(',', array_fill(0, count($idBatch), '?')) . ')'
                );
                $rejectedCheck->execute($idBatch);
                if ((int) $rejectedCheck->fetchColumn() > 0) {
                    throw new \RuntimeException('موارد ردشده قابل ثبت در راهکاران نیستند؛ صفحه را تازه‌سازی کنید.');
                }
            }

            // Validate that every explicitly selected row is still the latest approved agreement.
            $selectedRows = [];
            foreach (array_chunk($selectedIds, 1500) as $idBatch) {
                $idMarks = implode(',', array_fill(0, count($idBatch), '?'));
                $latestSql = "WITH latest_approved AS (
                    SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.CreatedDate,
                           m.PaymentAgreementID,m.netamount,
                           ROW_NUMBER() OVER (
                               PARTITION BY m.ProductCode,m.PaymentAgreementID
                               ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC
                           ) AS agreement_row_number
                    FROM dbo.ProductPriceMonitor AS m
                    WHERE ISNULL(m.Approved,0)=1
                )
                SELECT PriceMonitorID,ProductCode,InquiryDate,PaymentAgreementID,netamount
                FROM latest_approved
                WHERE agreement_row_number=1
                  AND PriceMonitorID IN ($idMarks)";
                $statement = $pricing->prepare($latestSql);
                $statement->execute($idBatch);
                $selectedRows = array_merge($selectedRows, $statement->fetchAll(\PDO::FETCH_ASSOC));
            }

            $foundIds = array_map(static fn(array $row): int => (int)$row['PriceMonitorID'], $selectedRows);
            sort($foundIds);
            if ($foundIds !== $selectedIds) {
                throw new \RuntimeException('بعض ردیف‌های انتخاب‌شده دیگر آخرین توافق تأییدشده نیستند؛ صفحه را تازه‌سازی و دوباره انتخاب کنید.');
            }

            // Keep the exact rows submitted by the user's selected checkboxes.
            // Never expand a selected product into agreements from unchecked rows.
            // Duplicate checks and grouping operate only on these selected rows.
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

            // Group selected, still-unregistered agreements by exact InquiryDate second and net fee.
            $groups = [];
            foreach ($selectedRows as $row) {
                $code = trim((string)$row['ProductCode']);
                $date = RahkaranRegistrationService::dateTimeString($row['InquiryDate']);
                $agreementId = (int)$row['PaymentAgreementID'];
                $registeredKey = $code . '|' . $date . '|' . $agreementId;
                if (isset($registeredKeys[$registeredKey])) {
                    continue;
                }

                $fee = (float)$row['netamount'];
                if (!is_finite($fee) || $fee <= 0) {
                    throw new \RuntimeException('مبلغ خالص یکی از توافق‌های انتخاب‌شده معتبر نیست.');
                }
                $feeSql = number_format($fee, 6, '.', '');
                $groupKey = $code . '|' . $date . '|' . $feeSql;

                if (!isset($groups[$groupKey])) {
                    $groups[$groupKey] = [
                        'code' => $code,
                        'date' => $date,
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
                    WHERE ISNULL(m.Approved,0)=1
                ),
                latest_approved_rows AS (
                    SELECT *
                    FROM ranked_prices
                    WHERE agreement_row_number=1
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

        $rejectedStmt = $pdo->query('SELECT price_monitor_id FROM dbo.rahkaran_registration_rejections');
        $rejectedIds = array_fill_keys(array_map('intval', $rejectedStmt->fetchAll(\PDO::FETCH_COLUMN)), true);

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

            // A newer registered date for a product supersedes older dates in this list.
            $latestRegisteredDates = [];
            try {
                foreach (array_chunk($codes, 1000) as $codeBatch) {
                    $latestRegisteredDates += $rahkaran->latestRegisteredProductDatesByCodes($codeBatch);
                }
            } catch (\Throwable $latestDateError) {
                // A failure in the optional historical-date filter must not erase
                // otherwise valid preview rows. Exact duplicate keys are still checked.
                error_log('Rahkaran latest registered-date filter failed: ' . $latestDateError->getMessage());
                $latestRegisteredDates = [];
            }

            foreach ($rows as $row) {
                if (isset($rejectedIds[(int) ($row['PriceMonitorID'] ?? 0)])) {
                    continue;
                }
                $code = trim((string) ($row['ProductCode'] ?? ''));
                $date = RahkaranRegistrationService::dateTimeString($row['InquiryDate'] ?? '');
                if ($code === '' || $date === '') {
                    continue;
                }

                $agreementId = (int) ($row['PaymentAgreementID'] ?? 0);
                $key = $code . '|' . $date . '|' . $agreementId;
                if (isset($registeredKeys[$key])) {
                    continue;
                }
                if (isset($latestRegisteredDates[$code]) && $date < $latestRegisteredDates[$code]) {
                    continue;
                }
                $product = $products[$code] ?? [];
                $isQueue = (int) ($row['IsQueue'] ?? 0) === 1;
                $isBulk = !$isQueue && (int) ($row['IsCompanySource'] ?? 0) === 1;

                $dateJalali = Jalali::fromGregorian(substr($date, 0, 10));
                $time = strlen($date) >= 19 ? substr($date, 11, 8) : '';
                if ($time !== '') {
                    $dateJalali .= ' ' . $time;
                }

                // Each exact product/inquiry timestamp may have multiple net-price groups.
                // Payment agreements are grouped only when their final net amount matches.
                $netAmount = (string) ($row['netamount'] ?? '0');
                $netNumeric = (float) $netAmount;
                $priceGroupKey = number_format($netNumeric, 6, '.', '');
                // Payment agreements stay separate in the table; equal product/timestamp/fee rows
                // form one registration group and create separate ResultRows under one header.
                $groupKey = $code . '|' . $date . '|net:' . $priceGroupKey;

                if (!isset($items[$groupKey])) {
                    $items[$groupKey] = [
                        'key' => $groupKey,
                        'type' => $isQueue ? 'queue' : ($isBulk ? 'bulk' : 'list'),
                        'type_title' => $isQueue ? 'Queue' : ($isBulk ? 'Bulk' : 'List'),
                        'code' => $code,
                        'name' => (string) ($product['Name'] ?? ''),
                        'product_id' => (int) ($product['ProductID'] ?? 0),
                        'date' => $date,
                        'date_jalali' => Jalali::fromGregorian(substr($date, 0, 10)) . ' ' . substr($date, 11, 8),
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
