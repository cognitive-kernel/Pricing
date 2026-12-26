<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Security;
use App\Core\View;
use App\Services\AuditService;
use App\Services\PermissionService;
use App\Services\MarketPriceCalculator;
use App\Services\RahkaranPriceService;
use App\Support\Jalali;
use PDO;

final class PriceController
{
    private function latestPricesSql(): string
    {
        return "SELECT * FROM (
            SELECT
                m.*,
                m.ProductCode product_code,
                m.InquiryDate price_received_at,
                m.Source supplier,
                m.Price unit_price,
                m.UnitID unit_id,
                ROW_NUMBER() OVER (
                    PARTITION BY m.ProductCode
                    ORDER BY m.InquiryDate DESC, m.PriceMonitorID DESC
                ) source_no
            FROM ProductPriceMonitor m
        ) ranked_prices
        WHERE source_no=1";
    }

    private function rowStatus($marketDate, ?array $rahkaran): array
    {
        if ($marketDate instanceof \DateTimeInterface) {
            $marketDate = $marketDate->format('Y-m-d H:i:s');
        } elseif ($marketDate !== null && $marketDate !== false) {
            $marketDate = (string) $marketDate;
        } else {
            $marketDate = null;
        }

        $marketDays = null;

        if ($marketDate) {
            $marketDays = max(0, (int) ((time() - strtotime($marketDate)) / 86400));
            if ($marketDays < 7) {
                return ['status' => 'green', 'required_sources' => 0, 'market_days' => $marketDays];
            }
        }

        if (!$rahkaran) {
            return ['status' => 'neutral', 'required_sources' => 0, 'market_days' => $marketDays];
        }

        $rahkaranDays = max(0, (int) ($rahkaran['Announcement_diff'] ?? 999));

        if ($marketDate === null && $rahkaranDays < 7) {
            return ['status' => 'yellow', 'required_sources' => 1, 'market_days' => null];
        }

        if (
            $rahkaranDays >= 7
            && $rahkaranDays <= 15
            && ($marketDate === null || ($marketDays !== null && $marketDays >= 7 && $marketDays <= 15))
        ) {
            return ['status' => 'orange', 'required_sources' => 2, 'market_days' => $marketDays];
        }

        if (
            $rahkaranDays > 15
            && ($marketDate === null || ($marketDays !== null && $marketDays > 15))
        ) {
            return ['status' => 'red', 'required_sources' => 3, 'market_days' => $marketDays];
        }

        return ['status' => 'neutral', 'required_sources' => 0, 'market_days' => $marketDays];
    }

    private function currentRequiredSources(array $product, ?array $rahkaranRow = null): int
    {
        $pdo = Database::connection();
        $s = $pdo->prepare('SELECT TOP 1 InquiryDate FROM ProductPriceMonitor WHERE ProductCode=:code ORDER BY InquiryDate DESC,PriceMonitorID DESC');
        $s->execute(['code' => (string) $product['product_code']]);
        $marketDate = $s->fetchColumn();
        if ($marketDate instanceof \DateTimeInterface) {
            $marketDate = $marketDate->format('Y-m-d H:i:s');
        } elseif ($marketDate !== false && $marketDate !== null) {
            $marketDate = (string) $marketDate;
        }

        if ($rahkaranRow === null) {
            $rahkaran = RahkaranPriceService::instance()->latestByCodes([(string) $product['product_code']]);
            $rahkaranRow = $rahkaran[(string) $product['product_code']] ?? null;
        }

        $row = $this->rowStatus($marketDate ?: null, $rahkaranRow);
        return $row['required_sources'];
    }

    public function index(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.view');

        $q = trim((string) ($_GET['q'] ?? ''));
        $statusFilter = (string) ($_GET['status_filter'] ?? 'all');
        if (!in_array($statusFilter, ['all', 'green', 'yellow', 'orange', 'red'], true)) {
            $statusFilter = 'all';
        }
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 100;

        try {
            $rahkaranRows = RahkaranPriceService::instance()->allRows();
        } catch (\Throwable $e) {
            error_log('Rahkaran lookup failed on prices page: ' . $e->getMessage());
            http_response_code(500);
            exit('دریافت اطلاعات راهکاران ناموفق بود.');
        }

        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rahkaranRows = array_values(array_filter($rahkaranRows, static function (array $row) use ($needle): bool {
                return str_contains(mb_strtolower((string) ($row['Code'] ?? '')), $needle)
                    || str_contains(mb_strtolower((string) ($row['Name'] ?? '')), $needle);
            }));
        }

        $pdo = Database::connection();

        $marketLatestByCode = [];
        $s = $pdo->query('SELECT ProductCode, MAX(InquiryDate) AS market_latest_date FROM ProductPriceMonitor GROUP BY ProductCode');
        foreach ($s->fetchAll() as $r) {
            $marketDate = $r['market_latest_date'] ?? null;
            if ($marketDate instanceof \DateTimeInterface) {
                $marketDate = $marketDate->format('Y-m-d H:i:s');
            } elseif ($marketDate !== null && $marketDate !== false) {
                $marketDate = (string) $marketDate;
            } else {
                $marketDate = null;
            }
            $marketLatestByCode[trim((string) $r['ProductCode'])] = $marketDate;
        }

        if ($statusFilter !== 'all') {
            $rahkaranRows = array_values(array_filter($rahkaranRows, function (array $row) use ($marketLatestByCode, $statusFilter): bool {
                $code = trim((string) ($row['Code'] ?? ''));
                $state = $this->rowStatus($marketLatestByCode[$code] ?? null, $row);
                return $state['status'] === $statusFilter;
            }));
        }

        $total = count($rahkaranRows);
        $offset = ($page - 1) * $perPage;
        $pageRows = array_slice($rahkaranRows, $offset, $perPage);

        $codes = array_values(array_unique(array_filter(array_map(
            static fn(array $row): string => trim((string) ($row['Code'] ?? '')),
            $pageRows
        ))));

        $expertsByCode = $codes ? RahkaranPriceService::instance()->expertsByCodes($codes) : [];

        $prices = [];
        if ($codes) {
            $in = implode(',', array_fill(0, count($codes), '?'));
            $s = $pdo->prepare('SELECT m.PriceMonitorID,m.ProductCode,m.InquiryDate,m.Source,m.Price,m.UnitID,m.CreatedDate,m.PaymentAgreementID,m.discountperc,m.grossprice,m.opration,m.netamount,m.payagrementperc FROM ProductPriceMonitor m INNER JOIN (SELECT ProductCode,MAX(InquiryDate) AS latest_date FROM ProductPriceMonitor WHERE ProductCode IN (' . $in . ') GROUP BY ProductCode) latest ON latest.ProductCode=m.ProductCode AND latest.latest_date=m.InquiryDate ORDER BY m.ProductCode,m.InquiryDate DESC,m.PriceMonitorID DESC');
            $s->execute($codes);
            $marketRows = $s->fetchAll();
            $agreementIds = array_values(array_unique(array_map(
                static fn(array $row): int => (int) ($row['PaymentAgreementID'] ?? 0),
                $marketRows
            )));
            $agreementTitles = RahkaranPriceService::instance()->paymentAgreementTitlesByIds($agreementIds);

            foreach ($marketRows as $r) {
                $r['price_received_at'] = $r['InquiryDate'];
                $r['supplier'] = $r['Source'];
                $r['unit_price'] = $r['Price'];
                $r['unit_id'] = $r['UnitID'];
                $agreementId = (int) ($r['PaymentAgreementID'] ?? 0);
                $r['PaymentAgreementTitle'] = $agreementTitles[$agreementId] ?? '';
                $prices[trim((string) $r['ProductCode'])][] = $r;
            }

            foreach ($prices as $code => $marketRowsByCode) {
                $prices[$code] = MarketPriceCalculator::groupByPaymentAgreement($marketRowsByCode);
            }
        }

        $products = [];
        foreach ($pageRows as $row) {
            $code = trim((string) ($row['Code'] ?? ''));
            $marketDate = $marketLatestByCode[$code] ?? null;
            $unitName = (string) ($row['Announcement_unit'] ?? '');
            // UnitID must come from Rahkaran's Product.UnitRef, not from prior market rows.
            $unitId = (int) ($row['Announcement_unit_id'] ?? 0);
            if ($unitId < 1 && !empty($prices[$code][0]['unit_id'])) {
                $unitId = (int) $prices[$code][0]['unit_id'];
            }

            $state = $this->rowStatus($marketDate, $row);
            $products[] = [
                'id' => 0,
                'product_code' => $code,
                'product_name' => (string) ($row['Name'] ?? ''),
                'expert' => (string) ($expertsByCode[$code] ?? ''),
                'unit_id' => $unitId,
                'unit_name' => $unitName,
                'registered_at' => null,
                'rahkaran' => $row,
                'market_latest_date' => $marketDate,
                'row_status' => $state['status'],
                'required_sources' => $state['required_sources'],
                'market_days' => $state['market_days'],
            ];
        }

        $pages = max(1, (int) ceil($total / $perPage));
        $data = compact('products', 'prices', 'q', 'statusFilter', 'page', 'pages', 'perPage', 'total');

        if (isset($_GET['ajax'])) {
            View::render('prices/table', $data);
            return;
        }

        View::render('prices/index', $data);
    }

    public function selectQueueList(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.view');
        Security::verifyCsrf();
        $code = trim((string) ($_POST['code'] ?? ''));
        $validCodes = array_map(static fn(array $row): string => trim((string) ($row['EntityGroupID'] ?? '')), RahkaranPriceService::instance()->entityGroups(2217));
        $_SESSION['pricing_queue_selected_code'] = $code !== '' && in_array($code, $validCodes, true) ? $code : '';
        $_SESSION['pricing_queue_source_agreement_ids'] = [];
        $_SESSION['pricing_queue_saved_count'] = 0;
        Security::redirect('/prices/queue');
    }

    public function filterQueueSourceAgreements(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.view');
        Security::verifyCsrf();
        $listCode = trim((string) ($_POST['list_code'] ?? ''));
        $validListCodes = array_map(static fn(array $row): string => trim((string) ($row['EntityGroupID'] ?? '')), RahkaranPriceService::instance()->entityGroups(2217));
        $_SESSION['pricing_queue_selected_code'] = $listCode !== '' && in_array($listCode, $validListCodes, true) ? $listCode : '';
        $requested = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['source_payment_agreement_ids'] ?? [])), static fn(int $id): bool => $id > 0)));
        $validIds = array_fill_keys(array_map(static fn(array $row): int => (int) ($row['PaymentAgreementID'] ?? 0), RahkaranPriceService::instance()->paymentAgreements()), true);
        $_SESSION['pricing_queue_source_agreement_ids'] = array_values(array_filter($requested, static fn(int $id): bool => isset($validIds[$id])));
        Security::redirect('/prices/queue');
    }

    public function queue(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.view');

        $pdo = Database::connection();
        $lists = RahkaranPriceService::instance()->entityGroups(2217);
        $selectedCode = trim((string) ($_SESSION['pricing_queue_selected_code'] ?? ''));
        unset($_SESSION['pricing_queue_selected_code']);
        $selectedListName = '';
        foreach ($lists as $listOption) {
            if (trim((string) ($listOption['EntityGroupID'] ?? '')) === $selectedCode) {
                $selectedListName = (string) ($listOption['Name'] ?? '');
                break;
            }
        }
        $validCodes = array_map(static fn(array $row): string => trim((string) ($row['EntityGroupID'] ?? '')), $lists);
        $members = [];
        $loadError = '';
        $paymentAgreements = [];
        $firstAdjustment = (string) ($_GET['first_adjustment'] ?? 'increase');
        $firstValue = (string) ($_GET['first_value'] ?? '0');
        $secondAdjustment = (string) ($_GET['second_adjustment'] ?? 'increase');
        $secondValue = (string) ($_GET['second_value'] ?? '0');
        if (!in_array($firstAdjustment, ['increase', 'decrease'], true)) {
            $firstAdjustment = 'increase';
        }
        if (!in_array($secondAdjustment, ['increase', 'decrease'], true)) {
            $secondAdjustment = 'increase';
        }
        $selectedPaymentAgreementId = max(0, (int) ($_GET['payment_agreement_id'] ?? 0));
        $sourcePaymentAgreementIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_SESSION['pricing_queue_source_agreement_ids'] ?? [])), static fn(int $id): bool => $id > 0)));

        if ($selectedCode !== '' && in_array($selectedCode, $validCodes, true)) {
            try {
                $service = RahkaranPriceService::instance();
                $members = $service->partGroupMembers($selectedCode);
                $paymentAgreements = $service->paymentAgreements();

                $codes = array_values(array_unique(array_filter(array_map(
                    static fn(array $member): string => trim((string) ($member['code'] ?? '')),
                    $members
                ), static fn(string $code): bool => $code !== '')));

                if ($codes) {
                    $rahkaranByCode = $service->rowsByCodes($codes);
                    $marksByCode = $service->productMarksByCodes($codes);
                    $cashPricesByCode = $service->latestCashPricesByCodes($codes);
                    $expertsByCode = $service->expertsByCodes($codes);

                    $in = implode(',', array_fill(0, count($codes), '?'));
                    $agreementFilterSql = $sourcePaymentAgreementIds ? ' AND PaymentAgreementID IN (' . implode(',', array_fill(0, count($sourcePaymentAgreementIds), '?')) . ')' : '';
                    $marketQuery = $pdo->prepare(
                        'SELECT PriceMonitorID, ProductCode, InquiryDate, Source, Price, netamount, PaymentAgreementID
                         FROM (
                             SELECT PriceMonitorID, ProductCode, InquiryDate, Source, Price, netamount, PaymentAgreementID,
                                    ROW_NUMBER() OVER (
                                        PARTITION BY ProductCode
                                        ORDER BY InquiryDate DESC, PriceMonitorID DESC
                                    ) AS rn
                             FROM dbo.ProductPriceMonitor
                             WHERE ProductCode IN (' . $in . ')' . $agreementFilterSql . '
                         ) latest_market
                         WHERE rn = 1'
                    );
                    $marketParams = $codes;
                    if ($sourcePaymentAgreementIds) {
                        $marketParams = array_merge($marketParams, $sourcePaymentAgreementIds);
                    }
                    $marketQuery->execute($marketParams);
                    $marketByCode = [];
                    foreach ($marketQuery->fetchAll(PDO::FETCH_ASSOC) as $marketRow) {
                        $marketByCode[trim((string) $marketRow['ProductCode'])] = $marketRow;
                    }

                    if ($sourcePaymentAgreementIds) {
                        // When filtering by a historical agreement, list only products
                        // with a prior record for that agreement, using the latest one.
                        $members = array_values(array_filter(
                            $members,
                            static fn(array $member): bool => isset($marketByCode[trim((string) ($member['code'] ?? ''))])
                        ));
                    }

                    foreach ($members as &$member) {
                        $code = trim((string) ($member['code'] ?? ''));
                        $rahkaranRow = $rahkaranByCode[$code] ?? [];
                        $member['secondcode'] = (string) ($marksByCode[$code] ?? '');
                        $member['expert'] = (string) ($expertsByCode[$code] ?? '');
                        $member['latest_cash_price'] = $cashPricesByCode[$code] ?? null;

                        if ($sourcePaymentAgreementIds) {
                            $marketRow = $marketByCode[$code];
                            $marketDate = $marketRow['InquiryDate'] ?? null;
                            if ($marketDate instanceof \DateTimeInterface) {
                                $marketDate = $marketDate->format('Y-m-d H:i:s');
                            } elseif ($marketDate !== null && $marketDate !== false) {
                                $marketDate = (string) $marketDate;
                            } else {
                                $marketDate = '';
                            }
                            $member['unit_id'] = (int) ($rahkaranRow['Announcement_unit_id'] ?? 0);
                            $member['unit_name'] = (string) ($rahkaranRow['Announcement_unit'] ?? '');
                            $member['latest_price'] = ($marketRow['netamount'] ?? null) !== null
                                ? (float) $marketRow['netamount']
                                : (float) ($marketRow['Price'] ?? 0);
                            $member['latest_price_source'] = (string) ($marketRow['Source'] ?? '');
                            $member['latest_price_date'] = $marketDate;
                            $member['latest_payment_agreement_id'] = (int) ($marketRow['PaymentAgreementID'] ?? 0);
                            $member['latest_price_monitor_id'] = (int) ($marketRow['PriceMonitorID'] ?? 0);
                            continue;
                        }

                        $candidates = [];

                        foreach ([
                            ['date' => $rahkaranRow['Announcement_date'] ?? null, 'price' => $rahkaranRow['Announcement_price'] ?? null, 'source' => 'اعلامیه راهکاران'],
                            ['date' => $rahkaranRow['invoice_date'] ?? null, 'price' => $rahkaranRow['invoice_price'] ?? null, 'source' => 'فاکتور راهکاران'],
                        ] as $candidate) {
                            if ($candidate['date'] !== null && $candidate['date'] !== '' && $candidate['price'] !== null && is_numeric($candidate['price'])) {
                                try {
                                    $candidate['sort_date'] = strtotime(Jalali::toGregorian((string) $candidate['date'])) ?: 0;
                                    $candidates[] = $candidate;
                                } catch (\Throwable $e) {
                                    // Ignore an invalid Rahkaran date and continue with other available sources.
                                }
                            }
                        }

                        $marketRow = $marketByCode[$code] ?? null;
                        if ($marketRow && is_numeric($marketRow['Price'] ?? null)) {
                            $marketDate = $marketRow['InquiryDate'] ?? null;
                            if ($marketDate instanceof \DateTimeInterface) {
                                $marketDate = $marketDate->format('Y-m-d');
                            }
                            $candidates[] = [
                                'date' => $marketDate ? (string) $marketDate : '',
                                'sort_date' => $marketDate ? (strtotime((string) $marketDate) ?: 0) : 0,
                                'price' => $marketRow['Price'],
                                'source' => 'رصد بازار',
                            ];
                        }

                        usort($candidates, static fn(array $a, array $b): int => ($b['sort_date'] ?? 0) <=> ($a['sort_date'] ?? 0));
                        $latest = $candidates[0] ?? null;
                        $member['unit_id'] = (int) ($rahkaranRow['Announcement_unit_id'] ?? 0);
                        $member['unit_name'] = (string) ($rahkaranRow['Announcement_unit'] ?? '');
                        $member['latest_price'] = $latest !== null ? (float) $latest['price'] : null;
                        $member['latest_price_source'] = (string) ($latest['source'] ?? '');
                        $member['latest_price_date'] = (string) ($latest['date'] ?? '');
                        $member['latest_price_monitor_id'] = ($latest !== null && ($latest['source'] ?? '') === 'رصد بازار' && $marketRow)
                            ? (int) ($marketRow['PriceMonitorID'] ?? 0)
                            : 0;
                    }
                    unset($member);
                }
            } catch (\Throwable $e) {
                error_log('Rahkaran list members or prices failed: ' . $e->getMessage());
                $loadError = 'دریافت اقلام یا قیمت‌ها از دیتابیس ناموفق بود. گزارش خطا در لاگ برنامه ثبت شد.';
            }
        } else {
            $selectedCode = '';
        }

        $savedCount = (int) ($_SESSION['pricing_queue_saved_count'] ?? 0);
        unset($_SESSION['pricing_queue_saved_count']);
        View::render('prices/queue', compact(
            'lists',
            'selectedCode',
            'selectedListName',
            'members',
            'loadError',
            'paymentAgreements',
            'selectedPaymentAgreementId',
            'sourcePaymentAgreementIds',
            'firstAdjustment',
            'firstValue',
            'secondAdjustment',
            'secondValue',
            'savedCount'
        ));
    }

    public function history(int $id): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.history.view');

        $pdo = Database::connection();
        $productCode = trim((string) ($_GET['product_code'] ?? ''));
        if ($productCode === '') {
            http_response_code(400);
            exit('کد کالا ارسال نشده است.');
        }

        // History must display the authoritative unit name from Rahkaran,
        // not the numeric UnitID or a stale value passed in the URL.
        $rahkaran = RahkaranPriceService::instance()->latestByCodes([$productCode]);
        $rahkaranRow = $rahkaran[$productCode] ?? null;

        $product = [
            'id' => 0,
            'product_code' => $productCode,
            'product_name' => trim((string) ($_GET['product_name'] ?? '')),
            'unit_id' => (int) ($rahkaranRow['Announcement_unit_id'] ?? ($_GET['unit_id'] ?? 0)),
            'unit_name' => trim((string) ($rahkaranRow['Announcement_unit'] ?? '')),
            'registered_at' => null,
        ];

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 50;

        $count = $pdo->prepare('SELECT COUNT(*) FROM dbo.ProductPriceMonitor WHERE ProductCode=:code');
        $count->execute(['code' => $productCode]);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        $s = $pdo->prepare(
            'SELECT PriceMonitorID,ProductCode,
                    CONVERT(varchar(19),InquiryDate,120) AS InquiryDate,
                    Source,Price,UnitID,PaymentAgreementID,
                    discountperc,grossprice,opration,netamount,payagrementperc,
                    CONVERT(varchar(19),CreatedDate,120) AS CreatedDate
             FROM dbo.ProductPriceMonitor
             WHERE ProductCode=:code
             ORDER BY InquiryDate DESC,PriceMonitorID DESC
             OFFSET :offset ROWS FETCH NEXT :limit ROWS ONLY'
        );
        $s->bindValue(':code', $productCode, PDO::PARAM_INT);
        $s->bindValue(':offset', $offset, PDO::PARAM_INT);
        $s->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $s->execute();
        $history = $s->fetchAll();
        $agreementIds = array_values(array_unique(array_map(static fn(array $row): int => (int) ($row['PaymentAgreementID'] ?? 0), $history)));
        $agreementTitles = RahkaranPriceService::instance()->paymentAgreementTitlesByIds($agreementIds);
        foreach ($history as &$historyRow) {
            $agreementId = (int) ($historyRow['PaymentAgreementID'] ?? 0);
            $historyRow['PaymentAgreementTitle'] = $agreementTitles[$agreementId] ?? '';
        }
        unset($historyRow);

        View::render('prices/history', compact('product', 'history', 'page', 'pages', 'perPage', 'total'));
    }

    public function historyChart(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.history.view');

        $productCode = trim((string) ($_GET['product_code'] ?? ''));
        if ($productCode === '') {
            http_response_code(400);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['error' => 'کد کالا ارسال نشده است.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $pdo = Database::connection();
        $s = $pdo->prepare(
            'SELECT CONVERT(varchar(19),InquiryDate,120) AS InquiryDate,
                    Price
             FROM dbo.ProductPriceMonitor
             WHERE ProductCode=:code
             ORDER BY InquiryDate ASC,PriceMonitorID ASC'
        );
        $s->execute(['code' => $productCode]);

        $points = [];
        foreach ($s->fetchAll() as $row) {
            $points[] = [
                'date' => Jalali::fromGregorian((string) $row['InquiryDate']),
                'price' => (float) $row['Price'],
            ];
        }

        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['points' => $points], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function form(?int $id = null): void
    {
        Auth::requireLogin();
        $editing = $id !== null;
        PermissionService::require(Auth::userId(), $editing ? 'prices.edit' : 'prices.create');

        $pdo = Database::connection();
        $product = null;
        $prices = [];
        $requiredSources = 0;
        $paymentAgreements = [];
        $selectedPaymentAgreementIds = [];

        if ($editing) {
            // This form is intentionally independent of products/Rahkaran relations.
            // The first page passes the product context directly in the URL.
            $productCode = trim((string) ($_GET['product_code'] ?? ''));
            $productName = trim((string) ($_GET['product_name'] ?? ''));
            $unitId = (int) ($_GET['unit_id'] ?? 0);
            $unitName = trim((string) ($_GET['unit_name'] ?? ''));
            $requiredSources = max(0, min(3, (int) ($_GET['required_sources'] ?? 0)));
            try {
                $paymentAgreements = RahkaranPriceService::instance()->paymentAgreements();
            } catch (\Throwable $e) {
                error_log('Payment agreement lookup failed: ' . $e->getMessage());
                http_response_code(500);
                exit('دریافت فهرست توافق پرداخت ناموفق بود.');
            }

            if ($productCode === '' || $productName === '') {
                http_response_code(400);
                exit('اطلاعات کالا ارسال نشده است.');
            }

            if ($unitId < 1) {
                $u = $pdo->prepare('SELECT TOP 1 UnitID FROM dbo.ProductPriceMonitor WHERE ProductCode=:code AND UnitID IS NOT NULL ORDER BY InquiryDate DESC,PriceMonitorID DESC');
                $u->execute(['code' => $productCode]);
                $unitId = (int) ($u->fetchColumn() ?: 0);
            }

            $product = [
                'id' => 0,
                'product_code' => $productCode,
                'product_name' => $productName,
                'unit_id' => $unitId,
                'unit_name' => $unitName,
                'registered_at' => null,
            ];

            $s = $pdo->prepare('SELECT m.PriceMonitorID,m.ProductCode,CONVERT(varchar(19),m.InquiryDate,120) AS InquiryDate,m.Source,m.Price,m.UnitID,m.PaymentAgreementID,m.discountperc,m.grossprice,m.opration,m.netamount,m.payagrementperc,CONVERT(varchar(19),m.CreatedDate,120) AS CreatedDate FROM dbo.ProductPriceMonitor m WHERE m.ProductCode=:code ORDER BY m.InquiryDate DESC,m.PriceMonitorID DESC');
            $s->execute(['code' => $productCode]);
            $prices = $s->fetchAll();
            $agreementIds = array_values(array_unique(array_filter(array_map(static fn(array $row): int => (int) ($row['PaymentAgreementID'] ?? 0), $prices), static fn(int $agreementId): bool => $agreementId > 0)));
            $selectedPaymentAgreementIds = $agreementIds;
            $agreementTitles = RahkaranPriceService::instance()->paymentAgreementTitlesByIds($agreementIds);
            foreach ($prices as &$priceRow) {
                $agreementId = (int) ($priceRow['PaymentAgreementID'] ?? 0);
                $priceRow['PaymentAgreementTitle'] = $agreementTitles[$agreementId] ?? '';
            }
            unset($priceRow);

            if ($requiredSources === 0) {
                $marketDate = $prices[0]['InquiryDate'] ?? null;
                $requiredSources = $this->requiredSourcesFromMarketDate($marketDate);
            }
        }

        View::render($editing ? 'prices/edit' : 'prices/create', compact('product', 'prices', 'requiredSources', 'paymentAgreements', 'selectedPaymentAgreementIds'));
    }

    private function requiredSourcesFromMarketDate(?string $marketDate): int
    {
        if (!$marketDate) {
            return 1;
        }
        $days = max(0, (int) ((time() - strtotime($marketDate)) / 86400));
        if ($days < 7) {
            return 0;
        }
        if ($days <= 15) {
            return 2;
        }
        return 3;
    }

    public function saveQueue(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.edit');
        Security::verifyCsrf();
        $isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $fail = static function (string $message, string $field = 'form') use ($isAjax, &$pdo): void {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(422);
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $message, 'field' => $field], JSON_UNESCAPED_UNICODE);
                return;
            }
            exit($message);
        };
        $pdo = Database::connection();
        $listCode = trim((string) ($_POST['list_code'] ?? ''));
        $listName = trim((string) ($_POST['list_name'] ?? ''));
        $agreementIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['payment_agreement_ids'] ?? [])), static fn(int $agreementId): bool => $agreementId > 0)));
        $items = $_POST['items'] ?? [];
        $expectedSelectedCount = filter_var($_POST['selected_item_count'] ?? 0, FILTER_VALIDATE_INT);
        $receivedSelectedCount = 0;
        if (is_array($items)) {
            foreach ($items as $submittedItem) {
                if (is_array($submittedItem) && !empty($submittedItem['selected'])) {
                    $receivedSelectedCount++;
                }
            }
        }
        if ($expectedSelectedCount !== false && $expectedSelectedCount > 0
            && $receivedSelectedCount !== $expectedSelectedCount) {
            $fail(
                'از ' . $expectedSelectedCount . ' کالای انتخاب‌شده، اطلاعات فقط ' . $receivedSelectedCount
                . ' کالا به سرور رسیده است. محدودیت ارسال فرم (max_input_vars) یا بارگذاری صفحه را بررسی کنید.',
                'items'
            );
            return;
        }
        $adjustmentSteps = $_POST['adjustment_steps'] ?? [];
        if (!is_array($adjustmentSteps) || count($adjustmentSteps) < 1 || count($adjustmentSteps) > 100) {
            $fail('حداقل یک مرحله و حداکثر ۱۰۰ مرحله تغییر قیمت تعریف کنید.', 'adjustment'); return;
        }
        $validatedSteps = [];
        foreach ($adjustmentSteps as $step) {
            if (!is_array($step)) {
                $fail('ساختار یکی از مراحل تغییر قیمت نامعتبر است.', 'adjustment'); return;
            }
            $type = (string) ($step['type'] ?? '');
            $percentText = str_replace(',', '.', trim((string) ($step['percent'] ?? '')));
            if (!in_array($type, ['increase', 'decrease'], true)
                || $percentText === '' || !is_numeric($percentText)
                || !is_finite((float) $percentText) || (float) $percentText < 0
                || ($type === 'decrease' && (float) $percentText > 100)) {
                $fail('نوع یا درصد یکی از مراحل تغییر قیمت نامعتبر است؛ درصد کاهش باید حداکثر ۱۰۰ باشد.', 'adjustment'); return;
            }
            $validatedSteps[] = ['type' => $type, 'percent' => (float) $percentText];
        }
        if ($listCode === '' || $listName === '' || !$agreementIds || !is_array($items)) {
            $fail('لیست، حداقل یک توافق پرداخت و اقلام معتبر الزامی است.', 'selection'); return;
        }
        $service = RahkaranPriceService::instance();
        $validList = false;
        foreach ($service->entityGroups(2217) as $listOption) {
            if (
                trim((string) ($listOption['EntityGroupID'] ?? '')) === $listCode
                && trim((string) ($listOption['Name'] ?? '')) === $listName
            ) {
                $validList = true;
                break;
            }
        }
        if (!$validList) {
            $fail('لیست انتخاب‌شده معتبر نیست.', 'list'); return;
        }
        $validAgreementIds = array_fill_keys(array_map(static fn(array $agreement): int => (int) ($agreement['PaymentAgreementID'] ?? 0), $service->paymentAgreements()), true);
        foreach ($agreementIds as $agreementId) {
            if (!isset($validAgreementIds[$agreementId])) {
                $fail('یکی از توافق‌های پرداخت انتخاب‌شده معتبر نیست.', 'agreement'); return;
            }
        }
        $insert = $pdo->prepare('INSERT INTO dbo.ProductPriceMonitor(ProductCode,InquiryDate,Source,Price,UnitID,PaymentAgreementID,discountperc,grossprice,opration,netamount,payagrementperc,userid,isexported,Approved,BasedOnPriceMonitorID,CreatedDate) VALUES(:code,:date,:source,:price,:unit,:agreement,:discount,:gross,:operation,:net,:agreement_percent,:userid,0,0,:based_on_monitor_id,GETDATE())');
        $validateBase = $pdo->prepare('SELECT ProductCode FROM dbo.ProductPriceMonitor WHERE PriceMonitorID=:id');
        $saved = 0;
        $pdo->beginTransaction();
        foreach ($items as $code => $item) {
            if (!is_array($item) || empty($item['selected'])) continue;
            // A manually entered price is valid even when no historical base price exists.
            $code = trim((string) $code);
            $baseMonitorId = max(0, (int) ($item['based_on_price_monitor_id'] ?? 0));
            if ($baseMonitorId > 0) {
                $validateBase->execute(['id' => $baseMonitorId]);
                $baseProductCode = $validateBase->fetchColumn();
                if ($baseProductCode === false || trim((string) $baseProductCode) !== $code) {
                    $fail('قیمت مبنای انتخاب‌شده برای این کالا معتبر نیست.', 'items'); return;
                }
            }
            $priceText = str_replace(',', '', trim((string) ($item['price'] ?? '')));
            $dateText = trim((string) ($item['inquiry_date'] ?? ''));
            if ($code === '' || $priceText === '' || !is_numeric($priceText)
                || (float) $priceText <= 0 || $dateText === '') {
                $fail(
                    'برای کالای انتخاب‌شده ' . ($code !== '' ? $code : '[بدون کد]') . ' باید مبلغ مثبت و تاریخ معتبر وارد شود.',
                    'items'
                );
                return;
            }
            try { $date = Jalali::toGregorian($dateText); }
            catch (\Throwable $e) { $fail('تاریخ رصد نامعتبر است.', 'items'); return; }
            $unitId = $service->unitIdByCode($code);
            if ($unitId === null) { $fail('واحد کالا در راهکاران پیدا نشد: ' . $code, 'items'); return; }
            $price = round((float) $priceText, 2);
            // The gross price remains the original base price; all adjustments
            // are compounded in order without intermediate rounding.
            $gross = $price;
            $netValue = $price;
            foreach ($validatedSteps as $step) {
                $factor = $step['percent'] / 100;
                $netValue = $step['type'] === 'decrease'
                    ? $netValue * (1 - $factor)
                    : $netValue * (1 + $factor);
                if (!is_finite($netValue)) {
                    $fail('نتیجه محاسبه مراحل تغییر قیمت معتبر نیست.', 'items'); return;
                }
            }
            if ($netValue <= 0) {
                $fail('مبلغ نهایی کالا باید بزرگ‌تر از صفر باشد.', 'items'); return;
            }
            // ProductPriceMonitor.netamount supports six decimal places; round only once.
            $net = round($netValue, 6);
            $discount = 0.0;
            $agreementPercent = 0.0;
            $operation = '1';
            foreach ($agreementIds as $agreementId) {
                $insert->execute(['code'=>$code,'date'=>$date,'source'=>$listName,'price'=>$price,'unit'=>$unitId,'agreement'=>$agreementId,'discount'=>$discount,'gross'=>$gross,'operation'=>(int)$operation,'net'=>$net,'agreement_percent'=>$agreementPercent,'userid'=>Auth::userId(),'based_on_monitor_id'=>$baseMonitorId > 0 ? $baseMonitorId : null]);
            }
            $saved++;
        }
        if ($saved < 1) { $fail('حداقل یک کالا را انتخاب کنید.', 'items'); return; }
        $pdo->commit();
        AuditService::log(Auth::userId(), 'price.monitor.queue.create', 'ProductPriceMonitor', $listCode, null, ['list_code'=>$listCode,'count'=>$saved]);
        if ($isAjax) { header('Content-Type: application/json; charset=UTF-8'); echo json_encode(['success' => true, 'message' => $saved . ' کالا ثبت شد.', 'saved' => $saved], JSON_UNESCAPED_UNICODE); return; }
        $_SESSION['pricing_queue_selected_code'] = $listCode;
        $_SESSION['pricing_queue_saved_count'] = $saved;
        Security::redirect('/prices/queue');
    }

    public function save(?int $id = null): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.edit');
        Security::verifyCsrf();

        $pdo = Database::connection();
        $postedCode = trim((string) ($_POST['product_code'] ?? ''));
        $postedProductCode = filter_var($postedCode, FILTER_VALIDATE_INT);
        if ($postedProductCode === false) {
            http_response_code(422);
            exit('کد کالا باید عددی باشد.');
        }
        if ($postedCode === '') {
            http_response_code(422);
            exit('کد کالا الزامی است.');
        }

        // UnitID must be read from Rahkaran at save time; never allow a NULL market UnitID.
        $unitId = RahkaranPriceService::instance()->unitIdByCode($postedCode);
        if ($unitId === null) {
            http_response_code(422);
            exit('واحد کالا در راهکاران پیدا نشد.');
        }
        $paymentAgreementIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['payment_agreement_ids'] ?? [])), static fn(int $agreementId): bool => $agreementId > 0)));
        if (!$paymentAgreementIds) {
            http_response_code(422);
            exit('حداقل یک توافق پرداخت را انتخاب کنید.');
        }

        $rahkaranService = RahkaranPriceService::instance();
        $validAgreementIds = array_fill_keys(array_map(static fn(array $agreement): int => (int) ($agreement['PaymentAgreementID'] ?? 0), $rahkaranService->paymentAgreements()), true);
        foreach ($paymentAgreementIds as $agreementId) {
            if (!isset($validAgreementIds[$agreementId])) {
                http_response_code(422);
                exit('یکی از توافق‌های پرداخت انتخاب‌شده معتبر نیست.');
            }
        }

        $paymentAgreementPercent = (float) ($_POST['payment_agreement_percent'] ?? 0);
        if ($paymentAgreementPercent < 0) {
            http_response_code(422);
            exit('درصد توافق پرداخت نامعتبر است.');
        }

        $rows = $_POST['prices'] ?? [];
        if (!is_array($rows) || count($rows) > 3) {
            http_response_code(422);
            exit('حداکثر سه رصد جدید در هر ثبت مجاز است.');
        }

        $valid = [];
        foreach ($rows as $row) {
            $source = trim((string) ($row['source'] ?? ''));
            $price = str_replace(',', '', trim((string) ($row['price'] ?? '')));
            $rowUnitId = (int) ($row['unit_id'] ?? 0);
            $discountPercent = (float) ($row['discount_percent'] ?? 0);
            $operationValue = (string) ($row['payment_operation'] ?? '1');
            $operation = $operationValue === '1' ? 1 : ($operationValue === '0' ? 0 : -1);
            $date = trim((string) ($row['inquiry_date'] ?? ''));

            if ($discountPercent < 0 || $discountPercent > 100) {
                http_response_code(422);
                exit('درصد تخفیف باید بین صفر تا صد باشد.');
            }

            // SQL Server column opration is BIT: 1 = جمع، 0 = منها.
            if ($operation < 0) {
                http_response_code(422);
                exit('عملیات نامعتبر است.');
            }

            // Optional rows have today's date prefilled, so an untouched row
            // must still be considered empty when source and price are both blank.
            if ($source === '' && $price === '') {
                continue;
            }

            if ($source === '' || $price === '' || $date === '') {
                http_response_code(422);
                exit('هر رصد قیمت باید منبع، قیمت و تاریخ داشته باشد.');
            }

            if (!is_numeric($price) || (float) $price < 0) {
                http_response_code(422);
                exit('قیمت نامعتبر است.');
            }

            try {
                $gregorianDate = Jalali::toGregorian($date);
            } catch (\Throwable $e) {
                http_response_code(422);
                exit('تاریخ رصد نامعتبر است.');
            }

            $priceValue = round((float) $price, 2);
            $grossPrice = round($priceValue - ($priceValue * $discountPercent / 100), 2);
            $netAmount = round($operation === 1
                ? $grossPrice + ($grossPrice * $paymentAgreementPercent / 100)
                : $grossPrice - ($grossPrice * $paymentAgreementPercent / 100), 2);

            $valid[] = [
                $source,
                $priceValue,
                $unitId > 0 ? $unitId : $rowUnitId,
                $gregorianDate,
                $discountPercent,
                $grossPrice,
                $operation,
                $netAmount,
            ];
        }

        if (!$valid) {
            http_response_code(422);
            exit('حداقل یک رصد قیمت باید ثبت شود.');
        }

        $requiredSources = max(0, min(3, (int) ($_POST['required_sources'] ?? 0)));

        if ($requiredSources > 0 && count($valid) < $requiredSources) {
            http_response_code(422);
            exit('برای این وضعیت حداقل ' . $requiredSources . ' قیمت جدید بازار باید ثبت شود.');
        }

        $s = $pdo->prepare('INSERT INTO ProductPriceMonitor(
                ProductCode,InquiryDate,Source,Price,UnitID,PaymentAgreementID,
                discountperc,grossprice,opration,netamount,payagrementperc,userid,isexported,Approved,CreatedDate
            ) VALUES(
                :code,DATEFROMPARTS(:year,:month,:day),:source,:price,
                :unit,:payment_agreement_id,
                :discountperc,:grossprice,:opration,
                :netamount,:payagrementperc,:userid,0,0,GETDATE()
            )');
        foreach ($valid as $row) {
            $s->bindValue(':code', (int) $postedProductCode, PDO::PARAM_INT);
            $s->bindValue(':year', (int) substr($row[3], 0, 4), PDO::PARAM_INT);
            $s->bindValue(':month', (int) substr($row[3], 5, 2), PDO::PARAM_INT);
            $s->bindValue(':day', (int) substr($row[3], 8, 2), PDO::PARAM_INT);
            $s->bindValue(':source', $row[0], PDO::PARAM_STR);
            $s->bindValue(':price', (string) $row[1], PDO::PARAM_STR);
            $s->bindValue(':unit', (int) $unitId, PDO::PARAM_INT);
            foreach ($paymentAgreementIds as $paymentAgreementId) {
                $s->bindValue(':payment_agreement_id', (int) $paymentAgreementId, PDO::PARAM_INT);
                $s->bindValue(':discountperc', (int) round($row[4]), PDO::PARAM_INT);
                $s->bindValue(':grossprice', number_format((float) $row[5], 2, '.', ''), PDO::PARAM_STR);
                $s->bindValue(':opration', (int) $row[6], PDO::PARAM_INT);
                $s->bindValue(':netamount', number_format((float) $row[7], 2, '.', ''), PDO::PARAM_STR);
                $s->bindValue(':payagrementperc', (int) round($paymentAgreementPercent), PDO::PARAM_INT);
                $s->bindValue(':userid', Auth::userId(), PDO::PARAM_INT);
                $s->execute();
            }
            continue;
        }

        AuditService::log(Auth::userId(), 'price.monitor.create', 'ProductPriceMonitor', $postedCode, null, [
            'code' => $postedCode,
            'count' => count($valid),
        ]);

        $saveAction = (string) ($_POST['save_action'] ?? 'back');
        if ($saveAction === 'stay') {
            $query = http_build_query([
                'product_code' => $postedCode,
                'product_name' => (string) ($_POST['product_name'] ?? ''),
                'unit_id' => $unitId,
                'unit_name' => (string) ($_POST['product_unit_name'] ?? ''),
            ]);
            Security::redirect('/prices/0/edit?' . $query);
        }

        Security::redirect('/prices/list');
    }



}
