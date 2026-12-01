<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\PermissionService;
use App\Services\RahkaranRegistrationService;
use App\Support\Jalali;

final class RahkaranRegistrationController
{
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
                    $pairs[] = ['code' => $code, 'date' => $date];
                }
            }
            $registeredKeys = $rahkaran->registeredProductDateKeys($pairs);

            foreach ($rows as $row) {
                $code = trim((string) ($row['ProductCode'] ?? ''));
                $date = RahkaranRegistrationService::dateTimeString($row['InquiryDate'] ?? '');
                if ($code === '' || $date === '') {
                    continue;
                }

                $minute = substr($date, 0, 16);
                $key = $code . '|' . $minute;
                if (isset($registeredKeys[$key])) {
                    continue;
                }

                $agreementId = (int) ($row['PaymentAgreementID'] ?? 0);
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
                $groupKey = $key . '|net:' . $priceGroupKey;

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
        View::render('rahkaran/registration', compact(
            'items',
            'q',
            'connectionStatus',
            'connectionError'
        ));
    }
}
