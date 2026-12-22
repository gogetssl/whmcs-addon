<?php

namespace MGModule\SSLCENTERWHMCS\eHelpers;

use Illuminate\Database\Capsule\Manager as Capsule;
use MGModule\SSLCENTERWHMCS\eServices\FlashService;

/**
 * "Link to API order ID" field of the admin service tab: points an SSL service at another GoGetSSL order,
 * e.g. a certificate that was bought or renewed by hand in the GoGetSSL account. The service then shows and
 * delivers that certificate, and the cron keeps it in sync.
 *
 * Only standard SSL orders (API v1). S/MIME, code signing, ACME and Plan + Automate services keep their own
 * item IDs and are not offered the field.
 */
class ApiOrderLink
{
    const FIELD = 'sslcenter_link_api_order_id';
    const FLASH = 'SSLCENTERWHMCS_LINK_API_ORDER_';

    /**
     * The field for the admin service tab, with the result of the last save (shown once).
     */
    public static function getField($serviceId, $currentRemoteId)
    {
        $html = '<input type="text" name="' . self::FIELD . '" value="" class="form-control input-inline input-200"'
            . ' placeholder="' . ($currentRemoteId ? 'Now: ' . (int) $currentRemoteId : 'Not linked') . '" autocomplete="off">'
            . '<div class="text-muted" style="font-size:11px;">Enter a GoGetSSL API order ID and save to show that certificate on this service,'
            . ' e.g. one bought or renewed in the GoGetSSL account. Leave empty to keep the current order.</div>';

        $result = self::takeResult($serviceId);
        if (is_array($result) && isset($result['message'])) {
            $html = '<div class="alert alert-' . ($result['success'] ? 'success' : 'danger') . '" style="margin:0 0 6px;padding:6px 10px;">'
                . htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8') . '</div>' . $html;
        }

        return $html;
    }

    /**
     * Saves the field (AdminServicesTabFieldsSave). Empty value = no change.
     */
    public static function saveFromRequest(array $params)
    {
        if (!isset($_POST[self::FIELD])) {
            return;
        }
        $value = trim((string) $_POST[self::FIELD]);
        if ($value === '') {
            return;
        }

        $serviceId = (int) $params['serviceid'];
        try {
            $message = self::link($serviceId, $value, $params);
            $result  = ['success' => true, 'message' => $message];
        } catch (\Exception $e) {
            $result = ['success' => false, 'message' => 'Not linked: ' . $e->getMessage()];
        }

        self::storeResult($serviceId, $result);
    }

    /**
     * The result is shown on the page WHMCS opens after the save. WHMCS has already written and closed the PHP
     * session when it calls the save hook, so it goes to WHMCS transient data (per admin and service, 10 minutes).
     */
    private static function storeResult($serviceId, array $result)
    {
        if (class_exists('\WHMCS\TransientData')) {
            \WHMCS\TransientData::getInstance()->store(self::resultKey($serviceId), json_encode($result), 600);
            return;
        }
        FlashService::set(self::resultKey($serviceId), $result);
    }

    private static function takeResult($serviceId)
    {
        $key = self::resultKey($serviceId);
        if (class_exists('\WHMCS\TransientData')) {
            $data = \WHMCS\TransientData::getInstance()->retrieve($key);
            if ($data) {
                \WHMCS\TransientData::getInstance()->delete($key);
                return json_decode($data, true);
            }
            return null;
        }
        return FlashService::getAndUnset($key);
    }

    private static function resultKey($serviceId)
    {
        return self::FLASH . (isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0) . '_' . (int) $serviceId;
    }

    /**
     * Links the service to the API order and refreshes the stored order data from the API.
     *
     * @return string the success message
     * @throws \Exception with a message for the admin
     */
    public static function link($serviceId, $apiOrderId, array $params)
    {
        if (!preg_match('/^\d{1,12}$/', (string) $apiOrderId) || (int) $apiOrderId <= 0) {
            throw new \Exception('the API order ID must be a number.');
        }
        $apiOrderId = (int) $apiOrderId;

        $hosting = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        if (!$hosting) {
            throw new \Exception('service #' . $serviceId . ' not found.');
        }
        if (self::isOwnItemProduct($params)) {
            throw new \Exception('this product type (S/MIME, code signing, ACME or Plan + Automate) can not be linked to another order.');
        }

        $sslRepo    = new \MGModule\SSLCENTERWHMCS\eRepository\whmcs\service\SSL();
        $sslService = $sslRepo->getByServiceId($serviceId);
        $previousId = $sslService ? (int) $sslService->remoteid : 0;
        if ($previousId === $apiOrderId) {
            throw new \Exception('the service is already linked to order ' . $apiOrderId . '.');
        }

        $other = Capsule::table('tblsslorders')->where('remoteid', (string) $apiOrderId)->where('serviceid', '!=', $serviceId)->value('serviceid');
        if ($other) {
            throw new \Exception('order ' . $apiOrderId . ' is already linked to service #' . (int) $other . '.');
        }

        $order = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi()->getOrderStatus($apiOrderId);
        if (!is_array($order) || empty($order['product_id'])) {
            throw new \Exception('order ' . $apiOrderId . ' was not found in your GoGetSSL account.');
        }
        if (isset($order['status']) && $order['status'] === 'cancelled') {
            throw new \Exception('order ' . $apiOrderId . ' is cancelled.');
        }
        $productId = isset($params['configoption1']) ? (string) $params['configoption1'] : '';
        if ($productId !== '' && (string) $order['product_id'] !== $productId) {
            throw new \Exception('order ' . $apiOrderId . ' is for GoGetSSL product ' . (int) $order['product_id']
                . ', this service sells product ' . (int) $productId . '. Change the product of the service first.');
        }

        if (!$sslService) {
            $sslService = new \MGModule\SSLCENTERWHMCS\eModels\whmcs\service\SSL();
            $sslService->setUserId((int) $hosting->userid);
            $sslService->setServiceId((string) $serviceId);
            $sslService->setAddonId(0);
            $sslService->setModule('SSLCENTERWHMCS');
            $sslService->setCertType('');
            $sslService->setCompletionDate('0000-00-00 00:00:00');
        }

        // the data of the previous order does not belong to the new certificate; the private key stays only
        // when the new order was placed with the same CSR
        $sameCsr    = !empty($order['csr_code']) && self::normalizePem($order['csr_code']) === self::normalizePem($sslService->getCsr());
        $keyRemoved = !$sameCsr && !empty($sslService->getPrivateKey());
        foreach (['crt', 'ca', 'san_details', 'synchronized', 'is_wildcard', 'partner_order_id', 'approveremail'] as $key) {
            $sslService->setConfigdataKey($key, null);
        }
        if (!$sameCsr) {
            $sslService->setConfigdataKey('csr', null);
            $sslService->setConfigdataKey('private_key', null);
        }
        $fields = (array) $sslService->getConfigdataKey('fields');
        unset($fields['sans_domains']);
        $sslService->setConfigdataKey('fields', $fields);
        if (!empty($order['domains'])) {
            $sslService->setSansDomains($order['domains']);
        }

        $sslService->setRemoteId((string) $apiOrderId);
        $sslService->setStatus('Completed');
        $sslService->save();

        (new \MGModule\SSLCENTERWHMCS\eServices\provisioning\UpdateConfigData($sslService, $order))->run();

        $domain = isset($order['domain']) ? trim((string) $order['domain']) : '';
        $domainNote = '';
        if ($domain !== '' && strcasecmp($domain, (string) $hosting->domain) !== 0) {
            Capsule::table('tblhosting')->where('id', $serviceId)->update(['domain' => $domain]);
            $domainNote = ', service domain changed from "' . $hosting->domain . '" to "' . $domain . '"';
        }

        $message = 'Service #' . $serviceId . ' linked to GoGetSSL API order ' . $apiOrderId
            . ($previousId ? ' (was ' . $previousId . ')' : '') . $domainNote
            . ($keyRemoved ? '; the stored private key was removed (it belongs to the previous order)' : '') . '.';

        logActivity('SSLCENTER WHMCS: ' . $message);
        (new \MGModule\SSLCENTERWHMCS\models\logs\Repository())->addLog((int) $hosting->userid, $serviceId, 'info', '[Link] ' . $message);

        return $message;
    }

    /**
     * S/MIME, code signing, ACME and Plan + Automate services keep their own item IDs.
     */
    public static function isOwnItemProduct(array $params)
    {
        $productId = isset($params['configoption1']) ? (int) $params['configoption1'] : 0;
        if ($productId && in_array($productId, array_map('intval', array_merge(SmimeProduct::getAllProductIds(), CodeSigningProduct::getAllProductIds())), true)) {
            return true;
        }
        return AcmeSubscription::isAcmeByServiceParams($params) || AisSubscription::isAisByServiceParams($params);
    }

    private static function normalizePem($pem)
    {
        return preg_replace('/\s+/', '', (string) $pem);
    }
}
