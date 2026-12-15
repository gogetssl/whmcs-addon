<?php

namespace MGModule\SSLCENTERWHMCS\eHelpers;

use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * New domain validation (DCV) data from GoGetSSL: one place for everything that must happen
 * after an order, renewal, reissue or validation method change.
 *
 * - fires the WHMCS hook "SSLCenter_DcvDataUpdated", so a hook can put the DNS records
 *   into the reseller's own DNS (new order, renewal, reissue from the client area, the admin
 *   area or the automatic reissue, change of validation method);
 * - adds the DNS records to the ModulesGarden DNS Manager 3 zone when that module is installed.
 *
 * Hook parameters:
 *   serviceid, userid   WHMCS service and client
 *   action              order | renew | reissue | dcv_change
 *   source              where it happened: client_area, admin_area, cron, ssl_configuration, invoice, whmcs_renew
 *   domain              main domain of the certificate
 *   api_order_id        GoGetSSL order ID
 *   api_response        answer of the API call (add order, renew order, reissue, change validation method)
 *   order_status        GoGetSSL order status with the current validation data (approver_method, san[].validation)
 *   dns_records         DNS validation records, each: domain, name, type (CNAME or TXT), value
 *
 * Errors in a hook or in DNS Manager never stop the order: they are written to the module log.
 */
class DcvData
{
    const HOOK = 'SSLCenter_DcvDataUpdated';

    const ACTION_ORDER      = 'order';
    const ACTION_RENEW      = 'renew';
    const ACTION_REISSUE    = 'reissue';
    const ACTION_DCV_CHANGE = 'dcv_change';

    /**
     * @param string     $action      one of the ACTION_* values
     * @param string     $source      client_area, admin_area, cron, ssl_configuration, invoice or whmcs_renew
     * @param int        $serviceId
     * @param int        $userId
     * @param string     $domain      main domain of the certificate
     * @param mixed      $apiOrderId  GoGetSSL order ID
     * @param array      $apiResponse answer of the API call
     * @param array|null $orderStatus order status if the caller has read it after the call; read here if it is missing
     */
    public static function publish($action, $source, $serviceId, $userId, $domain, $apiOrderId, $apiResponse = [], $orderStatus = null)
    {
        $apiResponse = is_array($apiResponse) ? $apiResponse : [];
        if (empty($apiOrderId) && !empty($apiResponse['order_id'])) {
            $apiOrderId = $apiResponse['order_id'];
        }

        if (!is_array($orderStatus) && !empty($apiOrderId)) {
            try {
                // reissue and validation method change answers carry no validation data
                if (!self::hasDcvData($apiResponse)) {
                    sleep(2);
                }
                $orderStatus = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi()->getOrderStatus($apiOrderId);
            } catch (\Exception $e) {
                $orderStatus = null;
                logModuleCall('sslcenter [dcv]', 'getOrderStatus', $apiOrderId, $e->getMessage());
            }
        }
        $orderStatus = is_array($orderStatus) ? $orderStatus : [];

        // order and renewal answers hold the validation data, a reissue only the order status
        $dcvSource = self::hasDcvData($apiResponse) ? $apiResponse : $orderStatus;
        if (empty($domain) && !empty($orderStatus['domain'])) {
            $domain = $orderStatus['domain'];
        }
        $records = self::getDnsRecords($dcvSource, $domain);

        try {
            run_hook(self::HOOK, [
                'serviceid'    => (int) $serviceId,
                'userid'       => (int) $userId,
                'action'       => (string) $action,
                'source'       => (string) $source,
                'domain'       => (string) $domain,
                'api_order_id' => $apiOrderId,
                'api_response' => $apiResponse,
                'order_status' => $orderStatus,
                'dns_records'  => $records,
            ]);
        } catch (\Throwable $e) {
            logModuleCall('sslcenter [dcv]', self::HOOK, 'service ' . (int) $serviceId, $e->getMessage());
        }

        try {
            self::addToDnsManager($records, $serviceId, $userId);
        } catch (\Throwable $e) {
            logModuleCall('sslcenter [dns]', 'DNS Manager', 'service ' . (int) $serviceId, $e->getMessage());
        }

        return $records;
    }

    /**
     * True if an API answer holds DNS, HTTP or e-mail validation data.
     */
    public static function hasDcvData($data)
    {
        if (!is_array($data)) {
            return false;
        }
        if (!empty($data['approver_method']) && is_array($data['approver_method'])) {
            return true;
        }
        if (!empty($data['san']) && is_array($data['san'])) {
            foreach ($data['san'] as $san) {
                if (!empty($san['validation']) && is_array($san['validation'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * DNS validation records of the main domain (approver_method.dns.record) and of every SAN (san[].validation.dns.record).
     *
     * @return array list of ['domain' => ..., 'name' => ..., 'type' => 'CNAME'|'TXT', 'value' => ...]
     */
    public static function getDnsRecords($data, $domain = '')
    {
        $records = [];
        if (!is_array($data)) {
            return $records;
        }
        if (!empty($data['approver_method']['dns']['record'])) {
            $record = self::parseRecord($data['approver_method']['dns']['record']);
            if ($record !== null) {
                $records[] = ['domain' => (string) $domain] + $record;
            }
        }
        if (!empty($data['san']) && is_array($data['san'])) {
            foreach ($data['san'] as $san) {
                if (empty($san['validation']['dns']['record'])) {
                    continue;
                }
                $record = self::parseRecord($san['validation']['dns']['record']);
                if ($record !== null) {
                    $records[] = ['domain' => isset($san['san_name']) ? (string) $san['san_name'] : ''] + $record;
                }
            }
        }
        return $records;
    }

    /**
     * Splits a GoGetSSL record line, e.g. '_dnsauth.example.com.   IN   TXT   "token"'
     * or '_hash.example.com CNAME target.comodoca.com.'.
     *
     * @return array|null ['name' => ..., 'type' => ..., 'value' => ...]
     */
    public static function parseRecord($line)
    {
        $line = trim((string) $line);
        if (!preg_match('/^(\S+)\s+(?:\d+\s+)?(?:IN\s+)?(CNAME|TXT)\s+(.+)$/i', $line, $m)) {
            return null;
        }
        $type  = strtoupper($m[2]);
        $value = trim($m[3]);
        if ($type === 'TXT' && strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
            $value = substr($value, 1, -1);
        }
        return [
            'name'  => rtrim($m[1], '.'),
            'type'  => $type,
            'value' => $value,
        ];
    }

    /**
     * Adds the records to ModulesGarden DNS Manager 3 (creates the zone if it is missing).
     * Nothing happens when DNS Manager 3 is not installed.
     */
    public static function addToDnsManager(array $records, $serviceId, $userId)
    {
        if (empty($records)) {
            return;
        }
        $whmcsRoot = dirname(dirname(dirname(dirname(__DIR__))));
        $apiFile   = $whmcsRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'dnsmanager.php';
        if (!file_exists($apiFile) || !Capsule::schema()->hasTable('DNSManager3_Zone')) {
            return;
        }

        $loader = $whmcsRoot . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'DNSManager3'
            . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'AppContext.php';
        $hasHelper = false;
        if (file_exists($loader)) {
            require_once $loader;
            $appContext = new \ModulesGarden\DNSManager3\Core\App\AppContext();
            $hasHelper = true;
        }

        sleep(2);
        foreach ($records as $record) {
            $zoneDomain = str_replace('*.', '', $record['domain']);
            if ($zoneDomain === '') {
                continue;
            }
            if ($hasHelper) {
                $helper     = new \ModulesGarden\DNSManager3\App\Legacy\DNSManager2\mgLibs\custom\helpers\DomainHelper($zoneDomain);
                $zoneDomain = $helper->getDomainWithTLD();
            }

            $zone = Capsule::table('DNSManager3_Zone')->where('name', $zoneDomain)->first();
            if (!isset($zone->id) || empty($zone->id)) {
                $postfields = [
                    'action'    => 'dnsmanager',
                    'dnsaction' => 'createZone',
                    'zone_name' => $zoneDomain,
                    'type'      => '2',
                    'relid'     => $serviceId,
                    'zone_ip'   => '',
                    'userid'    => $userId,
                ];
                $result = localAPI('dnsmanager', $postfields);
                logModuleCall('sslcenter [dns]', 'createZone', print_r($postfields, true), print_r($result, true));
                $zone = Capsule::table('DNSManager3_Zone')->where('name', $zoneDomain)->first();
            }

            if (isset($zone->id) && !empty($zone->id)) {
                $postfields = [
                    'dnsaction' => 'createRecords',
                    'zone_id'   => $zone->id,
                    'records'   => [[
                        'name' => $record['name'] . '.',
                        'type' => $record['type'],
                        'ttl'  => $record['type'] === 'CNAME' ? '3600' : '14440',
                        'data' => $record['value'],
                    ]],
                ];
                $result = localAPI('dnsmanager', $postfields);
                logModuleCall('sslcenter [dns]', 'updateZone', print_r($postfields, true), print_r($result, true));
            }
        }
    }
}
