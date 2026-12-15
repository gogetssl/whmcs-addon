<?php

namespace MGModule\SSLCENTERWHMCS\eServices\provisioning;

use Exception;
use Illuminate\Database\Capsule\Manager as Capsule;

class AdminReissueCertificate extends Ajax {

    private $p;
    private $serviceParams;
    private $product;

    function __construct(&$params) {
        $this->p = &$params;

    }

    public function run() {
        try {
            return $this->miniControler();
        } catch (Exception $ex) {
            $this->response(false, $ex->getMessage());
        }
    }

    private function miniControler() {


        if ($this->p['action'] === 'reissueCertificate') {
            return $this->reissueCertificate();
        }

        if ($this->p['action'] === 'webServers') {
            return $this->webServers();
        }

        if ($this->p['action'] === 'getApprovals') {
            return $this->getApprovals();
        }

    }

    private function reissueCertificate() {
        $this->validateSanDomains();
        $this->validateServerType();

        $sslRepo    = new \MGModule\SSLCENTERWHMCS\eRepository\whmcs\service\SSL();
        $sslService = $sslRepo->getByServiceId($this->p['serviceId']);

        if (is_null($sslService)) {
            throw new Exception('Create has not been initialized.');
        }

        if ($this->p['userID'] != $sslService->userid) {
            throw new Exception('An error occurred.');
        }

        // Certificate before the reissue: the validation must wait for the new one
        $previousConfigdata = (array) $sslService->configdata;
        $previousCrt        = isset($previousConfigdata['crt']) ? $previousConfigdata['crt'] : '';

        // validation method chosen for each name: e-mail, DNS, HTTP or HTTPS (as the product allows)
        $choices    = $this->getDcvChoices();
        $mainChoice = reset($choices);
        $oneMethod  = $this->isOneMethodBrand();

        $data = [
            'webserver_type' => $this->p['webServer'],
            'csr'            => $this->p['csr'],
            'dcv_method'     => $mainChoice['method'],
            'approver_email' => $mainChoice['method'] === 'email' ? $mainChoice['email'] : '',
        ];

        $sansDomains = [];

        // SANs whenever the product or the certificate has them (a product with SANs switched off must not drop them)
        if ($this->getSansLimit() || $this->getSansLimitWildcard()) {
            $sansDomains         = \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains($this->p['sanDomains']);
            $sansDomainsWildCard = \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains($this->p['sanDomainsWildcard']);
            $sansDomains         = array_merge($sansDomains, $sansDomainsWildCard);

            if (!empty($sansDomains)) {
                if ($oneMethod && in_array($mainChoice['method'], ['http', 'https'], true)) {
                    foreach ($sansDomains as $sanDomain) {
                        if (strpos(trim($sanDomain), '*.') === 0) {
                            throw new Exception('HTTP/HTTPS validation is not available for wildcard names: ' . $sanDomain . '. Choose DNS or e-mail.');
                        }
                    }
                }
                $sanMethods = [];
                foreach ($sansDomains as $sanDomain) {
                    $key = strtolower(trim($sanDomain));
                    if ($oneMethod) {
                        // DigiCert, GeoTrust, Thawte, RapidSSL: one method for all names
                        $sanMethods[] = $mainChoice['method'];
                        continue;
                    }
                    $choice       = isset($choices[$key]) ? $choices[$key] : $mainChoice;
                    $sanMethods[] = $choice['method'] === 'email' ? $choice['email'] : $choice['method'];
                }
                $data['dns_names']       = implode(',', $sansDomains);
                $data['approver_emails'] = implode(',', $sanMethods);
            }
        }

        $service = new \MGModule\SSLCENTERWHMCS\models\whmcs\service\Service($this->p['serviceId']);
        $product = new \MGModule\SSLCENTERWHMCS\models\whmcs\product\Product($service->productID);

        if($product->configuration()->text_name == '144')
        {
            $sansDomains             = \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains($this->p['sanDomains']);

            $data['dns_names'] = implode(',', $sansDomains);
            $data['approver_emails'] = $sslService->configdata->dcv_method;

            for($i=0;$i<count($sansDomains)-1;$i++)
            {
                $data['approver_emails'] .= ','.$sslService->configdata->dcv_method;
            }
            $data['dcv_method'] = $sslService->configdata->dcv_method;
        }

        $orderStatus = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi()->getOrderStatus($sslService->remoteid);

        $singleDomainsCount = $orderStatus['single_san_count'];
        $wildcardDomainsCount = $orderStatus['wildcard_san_count'];

        $csrCommonName = '';
        try {
            $decodedForSans = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi(false)->decodeCSR($this->p['csr']);
            $csrCommonName  = isset($decodedForSans['csrResult']['CN']) ? $decodedForSans['csrResult']['CN'] : '';
        } catch (\Exception $e) {
            $csrCommonName = isset($sslService->configdata->domain) ? $sslService->configdata->domain : '';
        }
        $toBuy = \MGModule\SSLCENTERWHMCS\eHelpers\SanList::getSlotsToBuy(
            $sslService,
            $csrCommonName,
            \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains((string) $this->p['sanDomains']),
            \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains((string) $this->p['sanDomainsWildcard']),
            $singleDomainsCount,
            $wildcardDomainsCount
        );
        \MGModule\SSLCENTERWHMCS\eHelpers\SanList::buySlots(
            \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi(),
            $sslService->remoteid,
            $toBuy['single'],
            $toBuy['wildcard']
        );

        $reissueData = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi()->reIssueOrder($sslService->remoteid, $data);
        sleep(2);
        $orderDetails = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi()->getOrderStatus($sslService->remoteid);
        $decodedCSR   = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi(false)->decodeCSR($this->p['csr']);

        // new validation data: SSLCenter_DcvDataUpdated hook + DNS Manager
        \MGModule\SSLCENTERWHMCS\eHelpers\DcvData::publish(
            \MGModule\SSLCENTERWHMCS\eHelpers\DcvData::ACTION_REISSUE, 'admin_area',
            $this->p['serviceId'], $sslService->userid, $decodedCSR['csrResult']['CN'],
            $sslService->remoteid, $reissueData, $orderDetails
        );


        $sslService->setConfigdataKey('servertype', $data['webserver_type']);
        $sslService->setConfigdataKey('csr', $data['csr']);
        // Reissued with another CSR: the stored key no longer belongs to the certificate
        \MGModule\SSLCENTERWHMCS\eHelpers\PrivateKey::dropIfNotMatchingCsr($sslService, $data['csr']);
        $sslService->setConfigdataKey('approveremail', $data['approver_email']);
        $sslService->setApproverEmails($data['approver_emails']);
        $sslService->setSansDomains($data['dns_names']);
        \MGModule\SSLCENTERWHMCS\eHelpers\SanList::storePurchased($sslService, $orderDetails, false);
        $sslService->save();

        try
        {
            $decodedCSR   = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi(false)->decodeCSR($this->p['csr']);
            \MGModule\SSLCENTERWHMCS\eHelpers\Invoice::insertDomainInfoIntoInvoiceItemDescription($this->p['serviceId'], $decodedCSR['csrResult']['CN'], true);

            $service = new \MGModule\SSLCENTERWHMCS\models\whmcs\service\Service($this->p['serviceId']);
            $service->save(array('domain' => $decodedCSR['csrResult']['CN']));

            $configDataUpdate = new \MGModule\SSLCENTERWHMCS\eServices\provisioning\UpdateConfigData($sslService);
            $configDataUpdate->run();
        }
        catch(Exception $e)
        {

        }

        // Automatic cPanel installation: validate (upload the validation file) and install the reissued certificate
        $reissuedDomain = !empty($decodedCSR['csrResult']['CN']) ? $decodedCSR['csrResult']['CN'] : $sslService->getDomain();
        \MGModule\SSLCENTERWHMCS\eHelpers\ReissueValidation::queue($sslService, $sslService->userid, $this->p['serviceId'], $reissuedDomain, $previousCrt);

        $this->response(true, 'Certificate was successfully reissued.');

    }

    private function webServers() {
        $this->moduleBuildParams();
        $apiProductId  = $this->serviceParams[ConfigOptions::API_PRODUCT_ID];
        $apiRepo       = new \MGModule\SSLCENTERWHMCS\eRepository\sslcenter\Products();
        $apiProduct    = $apiRepo->getProduct($apiProductId);
        $apiWebServers = \MGModule\SSLCENTERWHMCS\eRepository\sslcenter\WebServers::getAll($apiProduct->getWebServerTypeId());
        $this->response(true, 'Web Servers', $apiWebServers);

    }

    private function moduleBuildParams() {
        $this->serviceParams = \ModuleBuildParams($this->p['serviceId']);
        if (empty($this->serviceParams)) {
            throw new Exception('Can not build module params.');
        }
    }

    private function getApprovals() {
        $this->validateSanDomains();
        $this->validateSansDomainsWildcard();
        $this->validateServerType();
        $decodeCSR    = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi(false)->decodeCSR($this->p['csr']);

        $service = new \MGModule\SSLCENTERWHMCS\models\whmcs\service\Service($this->p['serviceId']);
        $product = new \MGModule\SSLCENTERWHMCS\models\whmcs\product\Product($service->productID);

        if($product->configuration()->text_name != '144')
        {
            if(isset($decodeCSR['csrResult']['errorMessage'])){
                throw new Exception($decodeCSR['csrResult']['errorMessage']);
            }
        }
        $mainDomain   = $decodeCSR['csrResult']['CN'];
        $domains      = $mainDomain . PHP_EOL . $this->p['sanDomains'].PHP_EOL.$this->p['sanDomainsWildcard'];
        $parseDomains = \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains(strtolower($domains));
        $SSLStepTwoJS = new SSLStepTwoJS($this->p);

        $sslRepo    = new \MGModule\SSLCENTERWHMCS\eRepository\whmcs\service\SSL();
        $sslService = $sslRepo->getByServiceId($this->p['serviceId']);
        $current    = isset($sslService->configdata->dcv_method) ? strtolower((string) $sslService->configdata->dcv_method) : '';

        $this->response(true, 'Validation Methods', [
            'domains'   => $SSLStepTwoJS->fetchApprovalEmailsForSansDomains($parseDomains),
            'methods'   => $this->getAvailableMethods(),
            'oneMethod' => $this->isOneMethodBrand(),
            'current'   => $current,
        ]);

    }

    /**
     * Validation methods of the product: email, dns, http, https (from the GoGetSSL product data).
     */
    private function getAvailableMethods() {
        $product = $this->getApiProductData();
        $methods = [];
        foreach (['email', 'dns', 'http', 'https'] as $method) {
            if (!is_array($product) || !array_key_exists('dcv_' . $method, $product) || !empty($product['dcv_' . $method])) {
                $methods[] = $method;
            }
        }
        return $methods;
    }

    /**
     * DigiCert, GeoTrust, Thawte and RapidSSL validate all names of the order with one method.
     */
    private function isOneMethodBrand() {
        $product = $this->getApiProductData();
        $brand   = is_array($product) && isset($product['brand']) ? strtolower((string) $product['brand']) : '';
        return in_array($brand, ['digicert', 'geotrust', 'thawte', 'rapidssl'], true);
    }

    private $apiProductData = null;

    private function getApiProductData() {
        if ($this->apiProductData !== null) {
            return $this->apiProductData;
        }
        if (empty($this->serviceParams)) {
            $this->moduleBuildParams();
        }
        $apiProductId = $this->serviceParams[ConfigOptions::API_PRODUCT_ID];
        $data         = false;
        if (Capsule::schema()->hasTable('mgfw_SSLCENTER_product_brand')
            && Capsule::schema()->hasColumn('mgfw_SSLCENTER_product_brand', 'data')) {
            $row = Capsule::table('mgfw_SSLCENTER_product_brand')->where('pid', $apiProductId)->first();
            if (isset($row->data)) {
                $data = json_decode($row->data, true);
            }
        }
        if (!is_array($data)) {
            try {
                $product = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi(false)->getProduct($apiProductId);
                $data    = isset($product['product']) ? $product['product'] : false;
            } catch (Exception $e) {
                $data = false;
            }
        }
        $this->apiProductData = is_array($data) ? $data : [];
        return $this->apiProductData;
    }

    /**
     * The validation method chosen for each name in the Reissue window, the main domain first:
     * [domain => ['method' => email|dns|http|https, 'email' => approver e-mail]].
     */
    private function getDcvChoices() {
        $posted = isset($this->p['dcvChoices']) && is_array($this->p['dcvChoices']) ? $this->p['dcvChoices'] : [];
        if (empty($posted)) {
            throw new Exception('Choose a validation method for each domain.');
        }
        $available = $this->getAvailableMethods();
        $choices   = [];
        foreach ($posted as $choice) {
            $domain = isset($choice['domain']) ? strtolower(trim((string) $choice['domain'])) : '';
            $method = isset($choice['method']) ? strtolower(trim((string) $choice['method'])) : '';
            $email  = isset($choice['email']) ? trim((string) $choice['email']) : '';
            if ($domain === '') {
                continue;
            }
            if (!in_array($method, $available, true)) {
                throw new Exception('Validation method "' . $method . '" is not available for this product (' . $domain . ').');
            }
            if (strpos($domain, '*.') === 0 && in_array($method, ['http', 'https'], true)) {
                throw new Exception('HTTP/HTTPS validation is not available for wildcard names: ' . $domain . '. Choose DNS or e-mail.');
            }
            if ($method === 'email' && strpos($email, '@') === false) {
                throw new Exception('Choose an approver e-mail for ' . $domain . '.');
            }
            $choices[$domain] = ['method' => $method, 'email' => $method === 'email' ? $email : ''];
        }
        if (empty($choices)) {
            throw new Exception('Choose a validation method for each domain.');
        }
        return $choices;
    }

    private function validateSanDomains() {
        $this->moduleBuildParams();
        $sansDomains = $this->p['sanDomains'];
        $sansDomains = \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains($sansDomains);

        $apiProductId     = $this->serviceParams[ConfigOptions::API_PRODUCT_ID];

        $invalidDomains = \MGModule\SSLCENTERWHMCS\eHelpers\Domains::getInvalidDomains($sansDomains, in_array($apiProductId, array(100, 99, 63)));

        if($apiProductId != '144') {

            if (count($invalidDomains)) {
                throw new Exception(\MGModule\SSLCENTERWHMCS\mgLibs\Lang::getInstance()->T('incorrectSans') . implode(', ', $invalidDomains));
            }

        } else {

            if (count($invalidDomains)) {

                $iperror = false;

                foreach($invalidDomains as $domainname)
                {
                    if(!filter_var($domainname, FILTER_VALIDATE_IP)) {
                        $iperror = true;
                    }
                }

                if ($iperror) {
                    throw new Exception('SANs are incorrect');
                }
            }

        }

        $includedSans = $this->serviceParams[ConfigOptions::PRODUCT_INCLUDED_SANS];
        $boughtSans   = $this->serviceParams['configoptions'][ConfigOptions::OPTION_SANS_COUNT];
        $sansLimit    = $this->getSansLimit();
        if (count($sansDomains) > $sansLimit) {
            throw new Exception(\MGModule\SSLCENTERWHMCS\mgLibs\Lang::getInstance()->T('exceededLimitOfSans'));
        }
    }

    private function validateSansDomainsWildcard() {
        $sansDomainsWildcard = $this->p['sanDomainsWildcard'];
        $sansDomainsWildcard = \MGModule\SSLCENTERWHMCS\eHelpers\SansDomains::parseDomains($sansDomainsWildcard);

        foreach($sansDomainsWildcard as $domain)
        {
            $check = substr($domain, 0,2);
            if($check != '*.')
            {
                throw new Exception('SAN\'s Wildcard are incorrect');
            }
            $domaincheck = \MGModule\SSLCENTERWHMCS\eHelpers\Domains::validateDomain(substr($domain, 2));
            if($domaincheck !== true)
            {
                throw new Exception('SAN\'s Wildcard are incorrect');
            }
        }

        if (count($sansDomainsWildcard) > $this->getSansLimitWildcard()) {
            throw new Exception(\MGModule\SSLCENTERWHMCS\mgLibs\Lang::T('sanLimitExceededWildcard'));
        }
    }

    private function validateServerType() {
        if($this->p['webServer'] == 0) {
            throw new Exception('You must select client server type');
        }
    }

    private $reissueLimits = null;

    /**
     * SAN limits of the reissue: the product limits, but never fewer than the names the certificate already has.
     */
    private function getReissueLimits() {
        if ($this->reissueLimits === null) {
            if (empty($this->serviceParams)) {
                $this->moduleBuildParams();
            }
            $sslRepo    = new \MGModule\SSLCENTERWHMCS\eRepository\whmcs\service\SSL();
            $sslService = $sslRepo->getByServiceId($this->p['serviceId']);
            $this->reissueLimits = \MGModule\SSLCENTERWHMCS\eHelpers\SanList::getReissueLimits(
                $this->serviceParams, $sslService, \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi()
            );
        }
        return $this->reissueLimits;
    }

    private function getSansLimit() {
        $limits = $this->getReissueLimits();
        return $limits['single'];
    }

    private function getSansLimitWildcard() {
        $limits = $this->getReissueLimits();
        return $limits['wildcard'];
    }
}
