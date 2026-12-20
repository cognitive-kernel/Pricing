<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Core\Security;
use App\Services\PermissionService;
use App\Services\RahkaranPriceService;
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
        SELECT m.PriceMonitorID FROM latest_approved m
        WHERE m.agreement_row_number=1
          AND m.PriceMonitorID IN ($marks)
          AND NOT EXISTS (
              SELECT 1 FROM dbo.rahkaran_registration_completed c
              WHERE c.price_monitor_id=m.PriceMonitorID
          )";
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

                $completedCheck = $pricing->prepare(
                    'SELECT COUNT_BIG(*) FROM dbo.rahkaran_registration_completed WHERE price_monitor_id IN ('
                    . implode(',', array_fill(0, count($idBatch), '?')) . ')'
                );
                $completedCheck->execute($idBatch);
                if ((int) $completedCheck->fetchColumn() > 0) {
                    throw new \RuntimeException('بعضی از موارد قبلاً در راهکاران ثبت شده‌اند؛ صفحه را تازه‌سازی کنید.');
                }
            }

            // Validate that every explicitly selected row is still the latest approved agreement.
            $selectedRows = [];
            foreach (array_chunk($selectedIds, 1500) as $idBatch) {
                $idMarks = implode(',', array_fill(0, count($idBatch), '?'));
                $latestSql = "WITH latest_approved AS (
                    SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.CreatedDate,
                           m.Source,m.PaymentAgreementID,m.netamount,
                           CASE WHEN EXISTS (
                               SELECT 1 FROM dbo.SupplierCO c
                               WHERE LTRIM(RTRIM(CONVERT(nvarchar(255),c.listname)))=LTRIM(RTRIM(m.Source))
                           ) THEN 1 ELSE 0 END AS IsCompanySource,
                           ROW_NUMBER() OVER (
                               PARTITION BY m.ProductCode,m.PaymentAgreementID
                               ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC
                           ) AS agreement_row_number
                    FROM dbo.ProductPriceMonitor AS m
                    WHERE ISNULL(m.Approved,0)=1
                )
                SELECT PriceMonitorID,ProductCode,InquiryDate,CreatedDate,Source,IsCompanySource,PaymentAgreementID,netamount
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
                $date = self::inquiryDateTimeString($row['InquiryDate'] ?? '', $row['CreatedDate'] ?? '');
                $createdAt = RahkaranRegistrationService::dateTimeString($row['CreatedDate'] ?? '');
                $agreementId = (int)($row['PaymentAgreementID'] ?? 0);
                if ($code === '' || !RahkaranRegistrationService::isValidDateTimeString($date)
                    || !RahkaranRegistrationService::isValidDateTimeString($createdAt)
                    || $agreementId <= 0 || !is_numeric($row['netamount'] ?? null)) {
                    throw new \RuntimeException('یکی از توافق‌های انتخاب‌شده دارای کد کالا، تاریخ، مبلغ یا شناسه توافق نامعتبر است.');
                }
                $pairs[] = ['code' => $code, 'date' => $date, 'agreement_id' => $agreementId];
            }

            $registeredKeys = [];
            foreach (array_chunk($pairs, 400) as $pairBatch) {
                $registeredKeys += $rahkaran->registeredProductAgreementKeys($pairBatch);
            }

            // First build one item candidate per selected product/date/final-fee group.
            // The common agreement set is then used to decide which candidates can
            // safely share a PriceList header.
            $productGroups = [];
            foreach ($selectedRows as $row) {
                $code = trim((string)$row['ProductCode']);
                $date = self::inquiryDateTimeString($row['InquiryDate'] ?? '', $row['CreatedDate'] ?? '');
                $createdAt = RahkaranRegistrationService::dateTimeString($row['CreatedDate'] ?? '');
                $source = trim((string)($row['Source'] ?? ''));
                $isCompanySource = (int)($row['IsCompanySource'] ?? 0) === 1;
                $agreementId = (int)$row['PaymentAgreementID'];
                $registeredKey = $code . '|' . $date . '|' . $agreementId;
                if (isset($registeredKeys[$registeredKey])) {
                    continue;
                }
                if ($source === '') {
                    throw new \RuntimeException('نام شرکت/منبع برای یکی از کالاهای انتخاب‌شده خالی است.');
                }

                $fee = (float)$row['netamount'];
                if (!is_finite($fee) || $fee <= 0) {
                    throw new \RuntimeException('مبلغ خالص یکی از توافق‌های انتخاب‌شده معتبر نیست.');
                }
                // Rahkaran prices must be whole units; any fractional amount rounds upward.
                $fee = ceil($fee);
                $feeSql = number_format($fee, 0, '.', '');
                $sourceKey = function_exists('mb_strtolower')
                    ? mb_strtolower($source, 'UTF-8')
                    : strtolower($source);
                $productGroupKey = hash('sha256', serialize([
                    $sourceKey,
                    $code,
                    $date,
                    $feeSql,
                ]));

                if (!isset($productGroups[$productGroupKey])) {
                    $productGroups[$productGroupKey] = [
                        'code' => $code,
                        'date' => $date,
                        'created_at' => $createdAt,
                        'source' => $source,
                        'source_key' => $sourceKey,
                        'is_company_source' => $isCompanySource,
                        'fee' => $fee,
                        'fee_sql' => $feeSql,
                        'agreements' => [],
                        'price_monitor_ids' => [],
                    ];
                }
                if ($createdAt < $productGroups[$productGroupKey]['created_at']) {
                    $productGroups[$productGroupKey]['created_at'] = $createdAt;
                }
                $productGroups[$productGroupKey]['agreements'][$agreementId] = true;
                $productGroups[$productGroupKey]['price_monitor_ids'][(int)$row['PriceMonitorID']] = true;
            }

            if (!$productGroups) {
                Security::redirect('/rahkaran/registration?registered=0&registration_error=already_registered');
            }

            // Selected items share a header when their source/company, exact
            // InquiryDate timestamp and complete selected agreement set match.
            // Do not depend on SupplierCO classification: valid company sources may
            // otherwise be labelled as ordinary lists and incorrectly split.
            $groups = [];
            foreach ($productGroups as $productGroup) {
                $agreementIds = array_map('intval', array_keys($productGroup['agreements']));
                sort($agreementIds);
                if (!$agreementIds) {
                    continue;
                }

                $headerKey = hash('sha256', serialize([
                    $productGroup['source_key'],
                    $productGroup['date'],
                    $agreementIds,
                ]));

                if (!isset($groups[$headerKey])) {
                    $groups[$headerKey] = [
                        'source' => $productGroup['source'],
                        'is_company_source' => $productGroup['is_company_source'],
                        'date' => $productGroup['date'],
                        'created_at' => $productGroup['created_at'],
                        'agreements' => $agreementIds,
                        'items' => [],
                        'product_codes' => [],
                        'price_monitor_ids' => [],
                    ];
                }

                if ($productGroup['created_at'] < $groups[$headerKey]['created_at']) {
                    $groups[$headerKey]['created_at'] = $productGroup['created_at'];
                }

                $code = $productGroup['code'];
                if (isset($groups[$headerKey]['product_codes'][$code])) {
                    $existingFee = $groups[$headerKey]['product_codes'][$code];
                    if ($existingFee !== $productGroup['fee_sql']) {
                        throw new \RuntimeException(
                            'برای کالای ' . $code . ' در یک مجموعه توافق مشترک، مبلغ نهایی متناقض است؛ سربرگ ساخته نشد.'
                        );
                    }
                    throw new \RuntimeException(
                        'کالای تکراری در گروه ثبت شرکت شناسایی شد: ' . $code
                    );
                }

                $groups[$headerKey]['product_codes'][$code] = $productGroup['fee_sql'];
                $itemMonitorIds = array_map('intval', array_keys($productGroup['price_monitor_ids']));
                sort($itemMonitorIds);
                $groups[$headerKey]['items'][] = [
                    'code' => $code,
                    'fee' => $productGroup['fee'],
                    'price_monitor_ids' => $itemMonitorIds,
                ];
                foreach ($itemMonitorIds as $monitorId) {
                    $groups[$headerKey]['price_monitor_ids'][$monitorId] = true;
                }
            }

            if (!$groups) {
                Security::redirect('/rahkaran/registration?registered=0&registration_error=already_registered');
            }

            $codes = [];
            foreach ($groups as $group) {
                foreach ($group['items'] as $item) {
                    $codes[] = $item['code'];
                }
            }
            $codes = array_values(array_unique($codes));
            $products = [];
            foreach (array_chunk($codes, 1000) as $codeBatch) {
                $products += $rahkaran->productDetailsByCodes($codeBatch);
            }

            foreach ($groups as $group) {
                $items = [];
                foreach ($group['items'] as $item) {
                    $product = $products[$item['code']] ?? null;
                    if (!$product || (int)($product['ProductID'] ?? 0) <= 0
                        || (int)($product['ProductUnitRef'] ?? 0) <= 0) {
                        throw new \RuntimeException('کالا یا واحد پایه آن در راهکاران پیدا نشد: ' . $item['code']);
                    }
                    $items[] = [
                        'code' => $item['code'],
                        'product_unit_ref' => (int)$product['ProductUnitRef'],
                        'fee' => $item['fee'],
                    ];
                }

                $jalaliDate = str_replace('/', '-', Jalali::fromGregorian(substr($group['date'], 0, 10)));
                $time = substr($group['created_at'], 11, 8);
                $hour = (string)(int)substr($time, 0, 2);

                // Make each header title unique for its exact product/fee and agreement set.
                // Sorting keeps the fingerprint stable regardless of submitted row order.
                $itemIdentity = $group['product_codes'];
                ksort($itemIdentity, SORT_STRING);
                $groupFingerprint = strtoupper(substr(hash('sha256', serialize([
                    $group['agreements'],
                    $itemIdentity,
                ])), 0, 10));
                $agreementTitles = RahkaranPriceService::instance()->paymentAgreementTitlesByIds($group['agreements']);
                $agreementNames = [];
                foreach ($group['agreements'] as $agreementId) {
                    $agreementName = trim((string) ($agreementTitles[(int) $agreementId] ?? ''));
                    $agreementNames[] = $agreementName !== ''
                        ? $agreementName
                        : 'توافق پرداخت ' . (int) $agreementId;
                }
                $headerTitle = trim($group['source']) . ' | ' . implode('، ', $agreementNames)
                    . ' | ' . $jalaliDate . ' ' . $hour . substr($time, 2)
                    . ' G' . $groupFingerprint;

                $result = $rahkaran->registerDraftGroup(
                    $items,
                    $group['agreements'],
                    $group['date'],
                    $headerTitle
                );
                if ((int)($result['State'] ?? 0) !== 1
                    || (int)($result['PriceListID'] ?? 0) <= 0
                    || trim((string)($result['PriceListNumber'] ?? '')) === '') {
                    throw new \RuntimeException('ثبت پیش‌نویس تأیید نشد: ' . implode('، ', array_column($group['items'], 'code')));
                }

                // Rahkaran commit has succeeded. Count it before local persistence
                // so a local-history failure is reported as a partial completion,
                // never as if the remote PriceList had not been created.
                $registeredCount++;
                $completedIds = array_map('intval', array_keys($group['price_monitor_ids']));
                sort($completedIds);
                if (!$completedIds) {
                    throw new \RuntimeException('شناسه ردیف‌های Pricing برای ثبت موفق در راهکاران موجود نیست.');
                }

                Database::transaction(static function (\PDO $transaction) use (
                    $completedIds,
                    $result
                ): void {
                    $insert = $transaction->prepare(
                        "IF NOT EXISTS (
                            SELECT 1
                            FROM dbo.rahkaran_registration_completed WITH (UPDLOCK,HOLDLOCK)
                            WHERE price_monitor_id = ?
                        )
                        INSERT INTO dbo.rahkaran_registration_completed
                            (price_monitor_id,registered_by,registered_at,rahkaran_price_list_id,rahkaran_price_list_number)
                        VALUES (?, ?, SYSDATETIME(), ?, ?)"
                    );
                    $userId = Auth::userId();
                    $priceListId = (int)$result['PriceListID'];
                    $priceListNumber = trim((string)$result['PriceListNumber']);
                    foreach ($completedIds as $monitorId) {
                        $insert->execute([
                            $monitorId,
                            $monitorId,
                            $userId,
                            $priceListId,
                            $priceListNumber,
                        ]);
                    }
                });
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
        $completedStmt = $pdo->query('SELECT price_monitor_id FROM dbo.rahkaran_registration_completed');
        $completedIds = array_fill_keys(array_map('intval', $completedStmt->fetchAll(\PDO::FETCH_COLUMN)), true);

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
            // Match the exact agreement-title lookup used by the price-approval page.
            $agreementTitles = RahkaranPriceService::instance()->paymentAgreementTitlesByIds($agreementIds);

            $pairs = [];
            foreach ($rows as $row) {
                $code = trim((string) ($row['ProductCode'] ?? ''));
                $date = self::inquiryDateTimeString($row['InquiryDate'] ?? '', $row['CreatedDate'] ?? '');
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
                $monitorId = (int)($row['PriceMonitorID'] ?? 0);
                if (isset($rejectedIds[$monitorId]) || isset($completedIds[$monitorId])) {
                    continue;
                }
                $code = trim((string) ($row['ProductCode'] ?? ''));
                $date = self::inquiryDateTimeString($row['InquiryDate'] ?? '', $row['CreatedDate'] ?? '');
                if ($code === '' || $date === '') {
                    continue;
                }

                $agreementId = (int) ($row['PaymentAgreementID'] ?? 0);
                $key = $code . '|' . $date . '|' . $agreementId;
                if (isset($registeredKeys[$key])) {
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

                // Keep company/source boundaries visible in the selectable preview.
                // Agreements remain separate columns; selected products are merged into one
                // header later only when company, exact timestamp and agreement set all match.
                $source = trim((string)($row['Source'] ?? ''));
                $sourceKey = function_exists('mb_strtolower')
                    ? mb_strtolower($source, 'UTF-8')
                    : strtolower($source);
                $netAmount = (string) ($row['netamount'] ?? '0');
                $netNumeric = (float) $netAmount;
                // Keep all payment agreements for the same product/source/timestamp
                // in one preview row, even when their final amounts differ.
                // Each agreement retains its own net amount in the separate columns.
                $groupKey = hash('sha256', serialize([$sourceKey, $code, $date]));

                if (!isset($items[$groupKey])) {
                    $items[$groupKey] = [
                        'key' => $groupKey,
                        'type' => $isQueue ? 'queue' : ($isBulk ? 'bulk' : 'list'),
                        'type_title' => $isQueue ? 'Queue' : ($isBulk ? 'Bulk' : 'List'),
                        'source' => $source,
                        'is_company_source' => (int)($row['IsCompanySource'] ?? 0) === 1,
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

    /**
     * InquiryDate stores the calendar date; CreatedDate supplies its actual time.
     * Use the combined timestamp consistently for preview, duplicate checks and Rahkaran.
     */
    private static function inquiryDateTimeString(mixed $inquiryDate, mixed $createdDate): string
    {
        $date = RahkaranRegistrationService::dateTimeString($inquiryDate);
        $createdAt = RahkaranRegistrationService::dateTimeString($createdDate);

        if (!RahkaranRegistrationService::isValidDateTimeString($date)
            || !RahkaranRegistrationService::isValidDateTimeString($createdAt)) {
            throw new \RuntimeException('تاریخ استعلام یا زمان ثبت آن معتبر نیست.');
        }

        return substr($date, 0, 10) . ' ' . substr($createdAt, 11, 8);
    }
}
