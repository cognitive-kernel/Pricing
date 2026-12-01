<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Security;
use App\Core\View;
use App\Services\PermissionService;
use App\Services\RahkaranPriceService;
use PDO;

final class RahkaranRegistrationController
{
    public function index(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'prices.approvals.view');

        $q = trim((string)($_GET['q'] ?? ''));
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
            $sql .= " AND (CONVERT(varchar(100),m.ProductCode) LIKE :code OR m.Source LIKE :source)";
            $params['code'] = '%'.$q.'%';
            $params['source'] = '%'.$q.'%';
        }
        $sql .= ' ORDER BY m.Source,m.ProductCode,m.InquiryDate,m.PaymentAgreementID,m.PriceMonitorID';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $codes = array_values(array_unique(array_filter(array_map(
            static fn(array $r): string => trim((string)$r['ProductCode']),
            $rows
        ))));
        $agreementIds = array_values(array_unique(array_filter(array_map(
            static fn(array $r): int => (int)($r['PaymentAgreementID'] ?? 0),
            $rows
        ))));

        $productNames = [];
        $agreementTitles = [];
        $unitNames = [];
        if ($codes || $agreementIds) {
            try {
                $rahkaran = RahkaranPriceService::instance();
                if ($agreementIds) {
                    $agreementTitles = $rahkaran->paymentAgreementTitlesByIds($agreementIds);
                }
                if ($codes) {
                    $productRows = $rahkaran->productDetailsByCodes($codes);
                    foreach ($productRows as $code => $productRow) {
                        $productNames[trim((string)$code)] = (string)($productRow['Name'] ?? '');
                        $unitNames[(int)($productRow['Announcement_unit_id'] ?? 0)] = (string)($productRow['Announcement_unit'] ?? '');
                    }
                }
            } catch (\Throwable $e) {
                error_log('Rahkaran registration preview enrichment failed: '.$e->getMessage());
            }
        }

        $headers = [];
        foreach ($rows as $row) {
            $isQueue = (int)($row['IsQueue'] ?? 0) === 1;
            $isBulk = !$isQueue && (int)$row['IsCompanySource'] === 1;
            $type = $isQueue ? 'queue' : ($isBulk ? 'bulk' : 'list');
            $source = trim((string)$row['Source']);
            $code = trim((string)$row['ProductCode']);
            $date = (string)$row['InquiryDate'];
            $agreementId = (int)($row['PaymentAgreementID'] ?? 0);
            $productTitle = trim($productNames[$code] ?? '') ?: ('کالای '.$code);
            $agreementTitle = trim($agreementTitles[$agreementId] ?? (string)$agreementId);
            $headerKey = $code.'|'.$date.'|'.$agreementId;
            $title = trim($productTitle.' '.$agreementTitle);
            if (!isset($headers[$headerKey])) {
                $headers[$headerKey] = [
                    'type'=>$type,
                    'type_title'=>$type === 'queue' ? 'Queue' : ($type === 'bulk' ? 'Bulk' : 'List'),
                    'title'=>$title,
                    'source'=>$source,
                    'products'=>[],
                    'record_count'=>0,
                ];
            }
            $productKey = $code.'|'.$date;
            if (!isset($headers[$headerKey]['products'][$productKey])) {
                $headers[$headerKey]['products'][$productKey] = [
                    'code'=>$code,
                    'name'=>$productNames[$code] ?? '',
                    'date'=>$date,
                    'unit'=>$unitNames[(int)($row['UnitID'] ?? 0)] ?? '',
                    'rows'=>[],
                ];
            }
            $headers[$headerKey]['products'][$productKey]['rows'][] = [
                'id'=>(int)$row['PriceMonitorID'],
                'price'=>(float)$row['Price'],
                'gross'=>(float)($row['grossprice'] ?? 0),
                'net'=>(float)($row['netamount'] ?? 0),
                'agreement_id'=>$agreementId,
                'agreement'=>$agreementTitles[$agreementId] ?? (string)$agreementId,
                'discount'=>(float)($row['discountperc'] ?? 0),
                'agreement_percent'=>(float)($row['payagrementperc'] ?? 0),
            ];
            $headers[$headerKey]['record_count']++;
        }

        foreach ($headers as &$header) {
            $header['products'] = array_values($header['products']);
            $header['product_count'] = count($header['products']);
        }
        unset($header);

        $headers = array_values($headers);
        View::render('rahkaran/registration', compact('headers','q'));
    }
}
