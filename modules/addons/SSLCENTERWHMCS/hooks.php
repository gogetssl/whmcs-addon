<?php
use Illuminate\Database\Capsule\Manager as Capsule;

if(!defined('DS'))define('DS',DIRECTORY_SEPARATOR);

add_hook("ClientAreaPage",1 ,function($vars) {

    global $CONFIG;

    if(substr($CONFIG['Version'],0,1) == '8')
    {
        if(isset($_GET['id'])) return true;

        $urldata = parse_url($_SERVER['HTTP_REFERER']);
        parse_str($urldata['query'], $query);

        $serviceid = null;

        foreach($query as $key => $value)
        {
            unset($query[$key]);
            $query[str_replace('amp;', '', $key)] = $value;
        }

        if (strpos($urldata['path'], 'clientsservices.php') !== false) {

            if(isset($query['id']) && !empty($query['id']))
            {
                $serviceid = $query['id'];
            }
            if(isset($query['productselect']) && !empty($query['productselect']))
            {
                $serviceid = $query['productselect'];
            }
            if($serviceid === null)
            {
                $service = Capsule::table('tblhosting')->select(['tblhosting.id as serviceid'])
                         ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
                        ->where('tblhosting.userid', $query['userid'])
                        ->where('tblproducts.servertype', 'SSLCENTERWHMCS')
                        ->first();
                $serviceid = $service->serviceid;
            }

            $service = Capsule::table('tblhosting')->where('id', $serviceid)->first();

            if(isset($service->packageid) && !empty($service->packageid))
            {
                $product = Capsule::table('tblproducts')->where('id', $service->packageid)->where('servertype', 'SSLCENTERWHMCS')->first();

                if(isset($product->id))
                {
                    redir('action=productdetails&id='.$serviceid, 'clientarea.php');
                }
            }
        }
    }
});


add_hook('ClientAreaPage', 1, function($params) {

    if($params['templatefile'] != 'invoice-payment' && $params['filename'] != 'viewinvoice')
    {
        \MGModule\SSLCENTERWHMCS\eHelpers\Invoice::createPendingPaymentInvoice();
        $checkInvoicePending = Capsule::table('mgfw_SSLCENTER_invoices_pendingpayment')->where('user_id', $_SESSION['uid'])->get();
        foreach($checkInvoicePending as $invoiceToPending)
        {
            $checkUnpaid = Capsule::table('tblinvoices')->where('id', $invoiceToPending->invoice_id)->where('status', 'Unpaid')->first();
            if(isset($checkUnpaid->id)) {
                Capsule::table('tblinvoices')->where('id', $invoiceToPending->invoice_id)->update(['status' => 'Payment Pending']);
                Capsule::table('mgfw_SSLCENTER_invoices_pendingpayment')->where('invoice_id', $invoiceToPending->invoice_id)->delete();
            }
        }
    }

    if($params['filename'] == 'viewinvoice' && $params['status'] == 'Payment Pending')
    {
        $hasSSLCenterProduct = Capsule::table('tblinvoiceitems')
            ->join('tblhosting', 'tblinvoiceitems.relid', '=', 'tblhosting.id')
            ->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
            ->where('tblinvoiceitems.invoiceid', $params['invoiceid'])
            ->where('tblinvoiceitems.type', 'Hosting')
            ->where('tblproducts.servertype', 'SSLCENTERWHMCS')
            ->exists();

        if($hasSSLCenterProduct)
        {
            Capsule::table('tblinvoices')->where('id', $params['invoiceid'])->update([
                'status' => 'Unpaid'
            ]);

            \MGModule\SSLCENTERWHMCS\eHelpers\Invoice::createPendingPaymentInvoice();
            $check = Capsule::table('mgfw_SSLCENTER_invoices_pendingpayment')->where('user_id', $_SESSION['uid'])->where('invoice_id', $params['invoiceid'])->first();
            if(!isset($check->id))
            {
                Capsule::table('mgfw_SSLCENTER_invoices_pendingpayment')->insert([
                    'user_id' => $_SESSION['uid'],
                    'invoice_id' => $params['invoiceid']
                ]);
            }

            redir('id='.$params['invoiceid'], 'viewinvoice.php');
        }
    }
});

add_hook('ClientAreaHeadOutput', 1, function($params)
{
    if($params['clientareaaction'] == 'services')
    {
          $services = Capsule::table('tblhosting')
                ->select(['tblhosting.id'])
                ->join('tblproducts', 'tblproducts.id','=', 'tblhosting.packageid')
                ->join('tblsslorders', 'tblsslorders.serviceid','=', 'tblhosting.id')
                ->where('tblhosting.userid', $_SESSION['uid'])
                ->where('tblsslorders.status', 'Awaiting Configuration')
                ->where('tblproducts.servertype', 'SSLCENTERWHMCS')
               ->get();
        
        $awaitingServicesSSLCENTER = [];
        foreach($services as $service)
        {
            $awaitingServicesSSLCENTER[$service->id] = $service->id;
        }
        
        
        
        return '<script type="text/javascript">
        $(document).ready(function () {
        
            var awaitingServicesSSLCENTER = '. json_encode($awaitingServicesSSLCENTER).';

            $("#tableServicesList tbody tr").each(function(index) {
                var serviceid = $(this).find("td:first-child").attr("data-element-id");
                
                if(awaitingServicesSSLCENTER[serviceid])
                {
                    $(this).find("td:nth-child(2)").append("<br><span class=\"label label-warning\">Awaiting Configuration</span>");
                }

            });
        });
    </script>';
    }
    
    $show = false;

    if ($params['filename'] === 'configuressl' && $params['loggedin'] == '1' && isset($_REQUEST['action']) && $_REQUEST['action'] === 'generateCsr')
    {
        $csrGenConf = (new \MGModule\SSLCENTERWHMCS\models\apiConfiguration\Repository())->get();
        if (empty($csrGenConf->display_csr_generator))
        {
            echo json_encode(['success' => false, 'msg' => 'The CSR generator is disabled.']);
            die();
        }
        $GenerateCsr = new MGModule\SSLCENTERWHMCS\eServices\provisioning\GenerateCSR($params, $_POST);
        echo $GenerateCsr->run();
        die();
    }
    if ($params['templatefile'] === 'clientareacancelrequest')
    {
        try
        {
            $service = \WHMCS\Service\Service::findOrFail($params['id']);
            if ($service->product->servertype === 'SSLCENTERWHMCS')
            {
                $show = true;
            }
        }
        catch (Exception $exc)
        {
            
        }
    }
    elseif ($params['modulename'] === 'SSLCENTERWHMCS')
    {
        $show = true;
    }
    if (!$show)
    {
        return '';
    }


    $url = $_SERVER['PHP_SELF'] . '?action=productdetails&id=' . $_GET['id'];

    return '<script type="text/javascript">
        $(document).ready(function () {
            var information = $("#Primary_Sidebar-Service_Details_Overview-Information"),
                    href = information.attr("href");
            if (typeof href === "string") {
                information.attr("href", "' . $url . '");
                information.removeAttr("data-toggle");
            }
        });
    </script>';
});
add_hook('ClientLogin', 1, function($vars)
{

    if (isset($_REQUEST['redirectToProductDetails'], $_REQUEST['serviceID']) && $_REQUEST['redirectToProductDetails'] === 'true' && is_numeric($_REQUEST['serviceID']))
    {
        $ca = new \WHMCS_ClientArea();
        if ($ca->isLoggedIn())
        {
            header('Location: clientarea.php?action=productdetails&id=' . $_REQUEST['serviceID']);
            die();
        }
    }
});

add_hook('InvoicePaid', 1, function($vars)
{
    require_once dirname(dirname(dirname(__DIR__))) . DIRECTORY_SEPARATOR . 'init.php';
    require_once __DIR__.DS.'Loader.php';

    new \MGModule\SSLCENTERWHMCS\Loader();
    \MGModule\SSLCENTERWHMCS\Addon::I(true);

    // a paid ACME renewal renews only the SANs in use: unused slots are removed from the service
    try {
        foreach (\MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::getRenewalServiceIdsOnInvoice($vars['invoiceid']) as $acmeServiceId) {
            \MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::trimUnusedSans($acmeServiceId);
        }
    } catch (\Throwable $e) {
        logActivity('SSLCenter ACME renewal SAN trim error: ' . $e->getMessage());
    }
    
    $invoiceGenerator = new \MGModule\SSLCENTERWHMCS\eHelpers\Invoice();
    
    $invoiceInfo = $invoiceGenerator->getInvoiceCreatedInfo($vars['invoiceid']);
    if (!empty($invoiceInfo)) {
        $isAcmeSubscription = \MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::isAcmeByServiceId($invoiceInfo['service_id']);
        $command = 'SendEmail';
        $postData = array(
            'id'          => $invoiceInfo['service_id'],
            'messagename' => $isAcmeSubscription ? \MGModule\SSLCENTERWHMCS\eServices\EmailTemplateService::SUBSCRIPTION_RENEWAL_TEMPLATE_ID : \MGModule\SSLCENTERWHMCS\eServices\EmailTemplateService::RENEWAL_TEMPLATE_ID
        );
        $adminUserName = \MGModule\SSLCENTERWHMCS\eHelpers\Admin::getAdminUserName();
        $results = localAPI($command, $postData, $adminUserName);
        $resultSuccess = $results['result'] == 'success';
        if (!$resultSuccess)
        {
            \MGModule\SSLCENTERWHMCS\eHelpers\Whmcs::savelogActivitySSLCenter('SSLCENTER WHMCS Notifier: Error while sending customer notifications (service ' . $invoiceInfo['service_id'] . '): ' . $results['message'], 0);
        }
    }
    
    $apiConf           = (new \MGModule\SSLCENTERWHMCS\models\apiConfiguration\Repository())->get();
    if(isset($apiConf->renew_new_order) && $apiConf->renew_new_order == '1')
    {
        if (!empty($invoiceInfo) && !\MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::isAcmeByServiceId($invoiceInfo['service_id'])) {
            modulecallfunction("Renew", $invoiceInfo['service_id']);
        }
        return true;
    }
    $invoiceGenerator->invoicePaid($vars['invoiceid']);
});


/*
 *
 * assign ssl summary stats to clieat area page 
 * 
 */

function SSLCENTER_displaySSLSummaryStats($vars)
{
    
    if (isset($vars['filename'], $vars['templatefile']) && $vars['filename'] == 'clientarea' && $vars['templatefile'] == 'clientareahome')
    {
        try
        {
            require_once __DIR__.DS.'Loader.php';
            new \MGModule\SSLCENTERWHMCS\Loader();

            GLOBAl $smarty;

            \MGModule\SSLCENTERWHMCS\Addon::I(true);

            $apiConf           = (new \MGModule\SSLCENTERWHMCS\models\apiConfiguration\Repository())->get();
            $displaySSLSummary = $apiConf->display_ca_summary;
            if (!(bool) $displaySSLSummary)
                return;

            $sslSummaryIntegrationCode = '';

            $titleLang       = \MGModule\SSLCENTERWHMCS\mgLibs\Lang::T('addonCA', 'sslSummary', 'title');
            $totalLang       = \MGModule\SSLCENTERWHMCS\mgLibs\Lang::T('addonCA', 'sslSummary', 'total');
            $unpaidLang      = \MGModule\SSLCENTERWHMCS\mgLibs\Lang::T('addonCA', 'sslSummary', 'unpaid');
            $processingLang  = \MGModule\SSLCENTERWHMCS\mgLibs\Lang::T('addonCA', 'sslSummary', 'processing');
            $expiresSoonLang = \MGModule\SSLCENTERWHMCS\mgLibs\Lang::T('addonCA', 'sslSummary', 'expiresSoon');
            $viewAll         = \MGModule\SSLCENTERWHMCS\mgLibs\Lang::T('viewAll');

            //get ssl statistics
            $sslSummaryStats = new MGModule\SSLCENTERWHMCS\eHelpers\SSLSummary($_SESSION['uid']);

            $totalOrders = $sslSummaryStats->getTotalSSLOrdersCount();

            if ((int) $totalOrders == 0)
                return '';

            $unpaidOrders      = $sslSummaryStats->getUnpaidSSLOrdersCount();
            $processingOrders  = $sslSummaryStats->getProcessingSSLOrdersCount();
            $expiresSoonOrders = $sslSummaryStats->getExpiresSoonSSLOrdersCount();

            $sslSummaryIntegrationCode .= "
                <div class=\"col-sm-12\">
                        <div menuitemname=\"SSL Order Summary\" class=\"panel panel-default panel-accent-gold\">
                                <div class=\"panel-heading\">
                                        <h3 class=\"panel-title\">
                                                <div class=\"pull-right\">
                                                        <a class=\"btn btn-default bg-color-gold btn-xs\"
                                                                href=\"index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=total\">
                                                                <i class=\"fas fa-plus\"></i>
                                                                $viewAll
                                                        </a>
                                                </div>
                                                <i class=\"fas fa-lock\"></i>
                                                $titleLang
                                        </h3>
                                </div>
                                <div>
                                        <div class=\"dsb-box col-sm-4\">
                                                <a href=\"index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=unpaid\">
                                                        <div><i class=\"fa fa-credit-card icon icon col-sm-12\"></i><span>$unpaidLang<u>$unpaidOrders</u></span></div>
                                                </a>
                                        </div>
                                        <div class=\"dsb-box col-sm-4\">
                                                <a href=\"index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=processing\">
                                                        <div><i class=\"fa fa-cogs icon col-sm-12\"></i><span>$processingLang<u>$processingOrders</u></span></div>
                                                </a>
                                        </div>
                                        <div class=\"dsb-box col-sm-4\">
                                                <a href=\"index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=expires_soon\">
                                                        <div><i class=\"fa fa-hourglass-half icon col-sm-12\"></i><span>$expiresSoonLang<u>$expiresSoonOrders</u></span></div>
                                                </a>
                                        </div>
                                </div>
                        </div>
                </div>";

            
            
            
            $smarty->assign('sslSummaryIntegrationCode', $sslSummaryIntegrationCode);
            
            global $smartyvalues; 
            $smartyvalues['sslSummaryIntegrationCode'] = $sslSummaryIntegrationCode;
        }
        catch (\Exception $e)
        {
            
        }
    }
}
add_hook('ClientAreaPage', 1, 'SSLCENTER_displaySSLSummaryStats');
add_hook('ClientAreaHeadOutput', 999999999999, 'SSLCENTER_displaySSLSummaryStats');

function SSLCENTER_loadSSLSummaryCSSStyle($vars)
{
    if (isset($vars['filename'], $vars['templatefile']) && $vars['filename'] == 'clientarea' && $vars['templatefile'] == 'clientareahome')
    {
        return <<<HTML
    <link href="./modules/addons/SSLCENTERWHMCS/templates/clientarea/default/assets/css/sslSummary.css" rel="stylesheet" type="text/css" />
HTML;
    }
}
add_hook('ClientAreaHeadOutput', 1, 'SSLCENTER_loadSSLSummaryCSSStyle');

function SSLCENTER_displaySSLSummaryInSidebar($secondarySidebar)
{
    GLOBAL $smarty;
    
    try
    {
        require_once __DIR__.DS.'Loader.php';
        new \MGModule\SSLCENTERWHMCS\Loader();

        \MGModule\SSLCENTERWHMCS\Addon::I(true);

        $apiConf           = (new \MGModule\SSLCENTERWHMCS\models\apiConfiguration\Repository())->get();
        
        if(!isset($apiConf->sidebar_templates) || empty($apiConf->sidebar_templates))
        {
            if (in_array($smarty->tpl_vars['templatefile']->value, array('clientareahome')) || !isset($_SESSION['uid']))
            {
                return;
            }
        }
        else
        {
            if (!in_array($smarty->tpl_vars['templatefile']->value, explode(',', $apiConf->sidebar_templates)) || !isset($_SESSION['uid']))
            {
                return;
            }
        }
        
        $displaySSLSummary = $apiConf->display_ca_summary;
        if (!(bool) $displaySSLSummary)
            return;

        //get ssl statistics
        $sslSummaryStats = new MGModule\SSLCENTERWHMCS\eHelpers\SSLSummary($_SESSION['uid']);

        $totalOrders       = $sslSummaryStats->getTotalSSLOrdersCount();
        if ((int) $totalOrders == 0)
            return '';
        $unpaidOrders      = $sslSummaryStats->getUnpaidSSLOrdersCount();
        $processingOrders  = $sslSummaryStats->getProcessingSSLOrdersCount();
        $expiresSoonOrders = $sslSummaryStats->getExpiresSoonSSLOrdersCount();

        /** @var \WHMCS\View\Menu\Item $secondarySidebar */
        $newMenu = $secondarySidebar->addChild(
                'uniqueMenuSLLSummaryName', array(
            'name'  => 'Home',
            'label' => \MGModule\SSLCENTERWHMCS\mgLibs\Lang::getInstance()->absoluteT('addonCA', 'sslSummary', 'title'),
            'uri'   => '',
            'order' => 99,
            'icon'  => '',
                )
        );
        $newMenu->addChild(
                'uniqueSubMenuSLLSummaryTotal', array(
            'name'  => 'totalOrders',
            'label' => \MGModule\SSLCENTERWHMCS\mgLibs\Lang::getInstance()->absoluteT('addonCA', 'sslSummary', 'total'),
            'uri'   => 'index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=total',
            'order' => 10,
            'badge' => $totalOrders,
                )
        );
        $newMenu->addChild(
                'uniqueSubMenuSLLSummaryUnpaid', array(
            'name'  => 'unpaidOrders',
            'label' => \MGModule\SSLCENTERWHMCS\mgLibs\Lang::getInstance()->absoluteT('addonCA', 'sslSummary', 'unpaid'),
            'uri'   => 'index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=unpaid',
            'order' => 11,
            'badge' => $unpaidOrders,
                )
        );
        $newMenu->addChild(
                'uniqueSubMenuSLLSummaryProcessing', array(
            'name'  => 'processingOrders',
            'label' => \MGModule\SSLCENTERWHMCS\mgLibs\Lang::getInstance()->absoluteT('addonCA', 'sslSummary', 'processing'),
            'uri'   => 'index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=processing',
            'order' => 12,
            'badge' => $processingOrders,
                )
        );
        $newMenu->addChild(
                'uniqueSubMenuSLLSummaryExpires', array(
            'name'  => 'expiresSoonOrders',
            'label' => \MGModule\SSLCENTERWHMCS\mgLibs\Lang::absoluteT('addonCA', 'sslSummary', 'expiresSoon'),
            'uri'   => 'index.php?m=SSLCENTERWHMCS&mg-page=Orders&type=expires_soon',
            'order' => 13,
            'badge' => $expiresSoonOrders,
                )
        );
    }
    catch (\Exception $e)
    {
        
    }
}
add_hook('ClientAreaSecondarySidebar', 1, 'SSLCENTER_displaySSLSummaryInSidebar');

//unable downgrade certificate sans if active
function SSLCENTER_unableDowngradeConfigOption($vars)
{
    if (isset($vars['filename'], $vars['templatefile'], $_REQUEST['type']) && $vars['filename'] == 'upgrade' && $_REQUEST['type'] == 'configoptions')
    {
        // Block the standard upgrade page for ACME products — they use the custom modal instead
        $serviceID = isset($_REQUEST['id']) && is_numeric($_REQUEST['id']) ? (int) $_REQUEST['id'] : null;
        if ($serviceID !== null && \MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::isAcmeByServiceId($serviceID))
        {
            redir('action=productdetails&id=' . $serviceID, 'clientarea.php');
        }

        if (isset($_SESSION['SSLCENTER_configOpsCustomValidateError']) && $_SESSION['SSLCENTER_configOpsCustomValidateError'] != '')
        {
            //diplay downgrade error message
            global $smarty;
            $error                                          = $_SESSION['SSLCENTER_configOpsCustomValidateError'];
            $_SESSION['SSLCENTER_configOpsCustomValidateError'] = '';
            unset($_SESSION['SSLCENTER_configOpsCustomValidateError']);

            $smarty->assign("errormessage", $error);
        }

        if (!isset($_REQUEST['step']) || $_REQUEST['step'] != '2')
            return;

        $serviceID = NULL;
        if (isset($_REQUEST['id']) && is_numeric($_REQUEST['id']))
            $serviceID = $_REQUEST['id'];

        if ($serviceID === NULL)
            return;

        $ssl        = new \MGModule\SSLCENTERWHMCS\eRepository\whmcs\service\SSL();
        $sslService = $ssl->getByServiceId($serviceID);
        //check if service id sslcenter product
        if (is_null($sslService) && $sslService->module != 'SSLCENTERWHMCS')
            return;

        // S/MIME and code signing (API v2) have no SAN upgrades and no API v1 order status
        if (\MGModule\SSLCENTERWHMCS\eHelpers\SmimeProduct::isSmimeByServiceId($serviceID)
            || \MGModule\SSLCENTERWHMCS\eHelpers\CodeSigningProduct::isCodeSigningByServiceId($serviceID))
            return;

        try
        {
            $orderStatus = \MGModule\SSLCENTERWHMCS\eProviders\ApiProvider::getInstance()->getApi()->getOrderStatus($sslService->remoteid);
        }
        catch (MGModule\SSLCENTERWHMCS\mgLibs\SSLCenterApiException $e)
        {
            return;
        }
        //get config option id related to sans_count and current value
        $CORepo = new \MGModule\SSLCENTERWHMCS\models\whmcs\service\configOptions\Repository($serviceID);
        if (isset($CORepo->{MGModule\SSLCENTERWHMCS\eServices\provisioning\ConfigOptions::OPTION_SANS_COUNT}))
        {
            $sanCountConfigOptionValue = $CORepo->{MGModule\SSLCENTERWHMCS\eServices\provisioning\ConfigOptions::OPTION_SANS_COUNT};
            $sanCountConfigOptionID    = $CORepo->getID(MGModule\SSLCENTERWHMCS\eServices\provisioning\ConfigOptions::OPTION_SANS_COUNT);
        }
        //array(COID => array('minQuantity' => int, 'maxQuantity' => int))
        $configOptionscustomMinMaxQuantities = array(
            $sanCountConfigOptionID => array(
                'min' => $sanCountConfigOptionValue,
                'max' => null
            )
        );
        $whmcs                               = WHMCS\Application::getInstance();
        $configoption                        = $whmcs->get_req_var("configoption");
        $configOptionsService                = new MGModule\SSLCENTERWHMCS\eServices\provisioning\ConfigOptions();
        $configOpsReturn                     = $configOptionsService->validateAndSanitizeQuantityConfigOptions($configoption, $configOptionscustomMinMaxQuantities);

        if ($orderStatus['status'] == 'active' AND $configOpsReturn)
        {
            $_SESSION['SSLCENTER_configOpsCustomValidateError'] = $configOpsReturn;
            redir('type=configoptions&id=' . $serviceID);
        }
    }
}
add_hook('ClientAreaPageUpgrade', 1, 'SSLCENTER_unableDowngradeConfigOption');

// "Buy more SANs": a paid SAN upgrade buys the new SAN slots at GoGetSSL and tells the client to add the names
add_hook('AfterConfigOptionsUpgrade', 1, function ($vars)
{
    try {
        require_once __DIR__ . DS . 'Loader.php';
        new \MGModule\SSLCENTERWHMCS\Loader();
        \MGModule\SSLCENTERWHMCS\Addon::I(true);

        if (!empty($vars['upgradeid'])) {
            \MGModule\SSLCENTERWHMCS\eServices\SanUpgradeService::afterConfigOptionsUpgrade((int) $vars['upgradeid']);
        }
    } catch (\Exception $e) {
        logActivity('SSLCenter SAN upgrade error: ' . $e->getMessage());
    }
});

function SSLCENTER_overideProductPricingBasedOnCommission($vars)
{
    
    require_once __DIR__.DS.'Loader.php';
    new \MGModule\SSLCENTERWHMCS\Loader();
    MGModule\SSLCENTERWHMCS\Addon::I(true);

    $return       = [];
    //load module products
    $products     = array();
    $productModel = new \MGModule\SSLCENTERWHMCS\models\productConfiguration\Repository();

    if(isset($_SESSION['uid']) && !empty($_SESSION['uid']))
    {
        $clientCurrency = getCurrency($_SESSION['uid']);
    }
    else
    {
        $currency = Capsule::table('tblcurrencies')->where('default', '1')->first();
        $clientCurrency['id'] = isset($_SESSION['currency']) && !empty($_SESSION['currency']) ? $_SESSION['currency'] : $currency->id; 
    }
    //get sslcenter all products
    foreach ($productModel->getModuleProducts() as $product)
    {
        
        if($product->servertype != 'SSLCENTERWHMCS')
        {
            continue;
        }
        
        if ($product->id == $vars['pid'])
        {
            $commission = MGModule\SSLCENTERWHMCS\eHelpers\Commission::getCommissionValue($vars);
            
            foreach ($product->pricing as $pricing)
            {
                if ($pricing->currency == $clientCurrency['id'])
                {
                    $priceField           = $vars['proddata']['billingcycle'];
                    if($priceField == 'onetime')
                    {
                        $priceField = 'monthly';
                    }

                    $return = ['recurring' => (float) $pricing->{$priceField} + (float) $pricing->{$priceField} * (float) $commission,];
                }
            }
        }
    }

    return $return;
}

add_hook('OrderProductPricingOverride', 1, 'SSLCENTER_overideProductPricingBasedOnCommission');

function SSLCENTER_overideDisaplayedProductPricingBasedOnCommission($vars)
{ 
    global $smarty;
    global $smartyvalues; 
    require_once __DIR__.DS.'Loader.php';
    
    new \MGModule\SSLCENTERWHMCS\Loader();
    MGModule\SSLCENTERWHMCS\Addon::I(true);
    if($vars['filename'] == 'cart' || $vars['filename'] == 'index' || $vars['filename'] == 'order')
    {
        switch ($smarty->tpl_vars['templatefile']->value)
        {
            case 'products':
                $products = $smarty->tpl_vars['products']->value;     
                foreach($products as $key => &$product)
                {
                    $productSSLCenter = Capsule::table('tblproducts')
                            ->where('id', $product['pid'])
                            ->where('servertype', 'SSLCENTERWHMCS')
                            ->first();
                    
                    if(isset($productSSLCenter->id) && !empty($productSSLCenter->id))
                    {
                    
                        $pid = $product['pid'];

                        $commission = MGModule\SSLCENTERWHMCS\eHelpers\Commission::getCommissionValue(array('pid' => $pid));            
                        $products[$key]['pricing'] = MGModule\SSLCENTERWHMCS\eHelpers\Whmcs::getPricingInfo($pid, $commission);
                    
                    }
                }

                $smartyvalues['products'] = $products;
                $smarty->assign('products', $products);
                break;
            case 'configureproduct':

                $pid = $smarty->tpl_vars['productinfo']->value['pid'];

                $productSSLCenter = Capsule::table('tblproducts')
                            ->where('id', $pid)
                            ->where('servertype', 'SSLCENTERWHMCS')
                            ->first();
                    
                if(isset($productSSLCenter->id) && !empty($productSSLCenter->id))
                {

                    $commission = MGModule\SSLCENTERWHMCS\eHelpers\Commission::getCommissionValue(array('pid' => $pid));
                    $pricing = MGModule\SSLCENTERWHMCS\eHelpers\Whmcs::getPricingInfo($pid, $commission);

                    $smartyvalues['pricing'] = $pricing;
                    $smarty->assign('pricing', $pricing);
                }
                break;
            default:
                break;
        } 
    
    }
    
}
add_hook('ClientAreaHeadOutput', 999999999999, 'SSLCENTER_overideDisaplayedProductPricingBasedOnCommission');

add_hook('InvoiceCreation', 1, function($vars) {

    $invoiceid = $vars['invoiceid'];

    // ---- Renewal Invoice notification for SSLCENTER products ----
    try {
        require_once __DIR__ . DS . 'Loader.php';
        new \MGModule\SSLCENTERWHMCS\Loader();

        $apiConf = (new \MGModule\SSLCENTERWHMCS\models\apiConfiguration\Repository())->get();
        if (isset($apiConf->automatic_processing_of_renewal_orders) && $apiConf->automatic_processing_of_renewal_orders == '1') {

            $renewalItems = Capsule::table('tblinvoiceitems')
                ->join('tblhosting', 'tblhosting.id', '=', 'tblinvoiceitems.relid')
                ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
                ->where('tblinvoiceitems.invoiceid', $invoiceid)
                ->where('tblinvoiceitems.type', 'Hosting')
                ->where('tblproducts.servertype', 'SSLCENTERWHMCS')
                ->select(['tblhosting.id as serviceid', 'tblhosting.userid', 'tblhosting.domain'])
                ->get();

            foreach ($renewalItems as $item) {
                if (\MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::isAcmeByServiceId($item->serviceid)) {
                    continue;
                }

                $sslRepo   = new \MGModule\SSLCENTERWHMCS\eRepository\whmcs\service\SSL();
                $sslConfig = $sslRepo->getByServiceId($item->serviceid);

                if (!$sslConfig || empty($sslConfig->getConfigdataKey('valid_till'))) {
                    continue;
                }

                $certExpiry = (string) $sslConfig->getConfigdataKey('valid_till');

                \MGModule\SSLCENTERWHMCS\eServices\EmailTemplateService::sendRenewalInvoiceEmail(
                    (int) $item->serviceid,
                    $item->domain,
                    $certExpiry,
                    $invoiceid
                );
            }
        }
    } catch (\Exception $e) {
        logActivity('SSLCenter InvoiceCreation hook error: ' . $e->getMessage());
    }
    // ---- End renewal invoice notification ----

    $items = Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceid)->where('type', 'Upgrade')->get();
    
    foreach ($items as $item)
    {
        $description = $item->description;
        
        $upgradeid = $item->relid;
        $upgrade = Capsule::table('tblupgrades')->where('id', $upgradeid)->first();
        
        $serviceid = $upgrade->relid;
        $service = Capsule::table('tblhosting')->where('id', $serviceid)->first();
        
        $productid = $service->packageid;
        $product = Capsule::table('tblproducts')->where('id', $productid)->where('paytype', 'onetime')->where('servertype', 'SSLCENTERWHMCS')->first();
        
        if(isset($product->configoption7) && !empty($product->configoption7))
        {
            
            if (strpos($description, '00/00/0000') !== false) {
                
                $description = str_replace('- 00/00/0000', '', $description);
                $length = strlen($description);
                $description = substr($description, 0, $length-13);
                
                Capsule::table('tblinvoiceitems')->where('id', $item->id)->update(array('description' => trim($description)));
                                
            }
            
        }
        
        
        
    }
    
});


add_hook('ShoppingCartValidateProductUpdate', 1, function($params) {
    require_once __DIR__ . DS . 'Loader.php';
    new \MGModule\SSLCENTERWHMCS\Loader();
    \MGModule\SSLCENTERWHMCS\Addon::I(true);

    $productNumber = isset($params['i']) ? (int) $params['i'] : (isset($_REQUEST['i']) ? (int) $_REQUEST['i'] : 0);

    $pid = 0;
    if (isset($_SESSION['cart']['products'][$productNumber]['pid'])) {
        $pid = (int) $_SESSION['cart']['products'][$productNumber]['pid'];
    } elseif (isset($params['pid'])) {
        $pid = (int) $params['pid'];
    } elseif (isset($_REQUEST['pid'])) {
        $pid = (int) $_REQUEST['pid'];
    }

    if (!$pid) {
        return;
    }

    if (!\MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::isAcmeByServiceParams(['pid' => $pid])) {
        return;
    }


    $configoptions = null;
    if (isset($params['configoption']) && is_array($params['configoption'])) {
        $configoptions = $params['configoption'];
    } elseif (isset($_REQUEST['configoption']) && is_array($_REQUEST['configoption'])) {
        $configoptions = $_REQUEST['configoption'];
    }

    if ($configoptions === null) {
        // Nothing was submitted, so fall back to the stored cart values rather than
        // treating the order as if it had no SANs at all.
        $configoptions = isset($_SESSION['cart']['products'][$productNumber]['configoptions'])
            ? $_SESSION['cart']['products'][$productNumber]['configoptions']
            : [];
    }


    $capacity = \MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::getSanCapacityByPid($pid, $configoptions);

    if (!$capacity['offered']) {
        return;
    }

    if ($capacity['single'] + $capacity['wildcard'] <= 0) {
        return [\MGModule\SSLCENTERWHMCS\mgLibs\Lang::absoluteT('acmeOrderRequiresAtLeastOneSan')];
    }
});

add_hook('ShoppingCartValidateCheckout', 1, function($params) {
    require_once __DIR__ . DS . 'Loader.php';
    new \MGModule\SSLCENTERWHMCS\Loader();
    \MGModule\SSLCENTERWHMCS\Addon::I(true);

    $errors   = [];
    $products = isset($_SESSION['cart']['products']) ? $_SESSION['cart']['products'] : [];

    foreach ($products as $product) {
        $pid = isset($product['pid']) ? (int) $product['pid'] : 0;
        if (!$pid) {
            continue;
        }

        if (!\MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::isAcmeByServiceParams(['pid' => $pid])) {
            continue;
        }

        $configoptions = isset($product['configoptions']) ? $product['configoptions'] : [];
        $capacity      = \MGModule\SSLCENTERWHMCS\eHelpers\AcmeSubscription::getSanCapacityByPid($pid, $configoptions);

        if (!$capacity['offered']) {
            continue;
        }

        if ($capacity['single'] + $capacity['wildcard'] <= 0) {
            $errors[] = \MGModule\SSLCENTERWHMCS\mgLibs\Lang::absoluteT('acmeOrderRequiresAtLeastOneSan');
        }
    }

    return $errors;
});

add_hook('ClientAreaHeadOutput', 1, function($vars) {
    $template = $vars['template'];

    if (strpos($template, 'lagom') === false) {
        return '';
    }

    require_once __DIR__ . DS . 'Loader.php';
    new \MGModule\SSLCENTERWHMCS\Loader();
    \MGModule\SSLCENTERWHMCS\Addon::I(true);

    $productModel = new \MGModule\SSLCENTERWHMCS\models\productConfiguration\Repository();
    $sslCommissions = [];

    foreach ($productModel->getModuleProducts() as $product) {
        if ($product->servertype !== 'SSLCENTERWHMCS') {
            continue;
        }
        $commission = \MGModule\SSLCENTERWHMCS\eHelpers\Commission::getCommissionValue(['pid' => $product->id]);
        if ($commission !== null && (float) $commission > 0) {
            $sslCommissions[(int) $product->id] = (float) $commission;
        }
    }

    $commissionsJson = json_encode($sslCommissions);

    return <<<HTML
<script type="text/javascript">
(function() {
    var sslCommissions = $commissionsJson;
    var cycleMonths = {monthly:1, quarterly:3, semiannually:6, annually:12, biennially:24, triennially:36};

    function applyCommission(pricing, commission, prefix) {
        Object.keys(pricing).forEach(function(cycle) {
            var p = pricing[cycle];
            var raw = parseFloat(p.rawPrice);
            if (isNaN(raw) || raw <= 0) return;
            var newRaw = raw * (1 + commission);
            var months = cycleMonths[cycle] || 1;
            p.rawPrice      = newRaw.toFixed(2);
            p.price         = prefix + newRaw.toFixed(2);
            p.finalPrice    = prefix + newRaw.toFixed(2);
            p.startingPrice = prefix + newRaw.toFixed(2);
            p.monthlyPrice  = prefix + (newRaw / months).toFixed(2);
        });
    }

    var XHRopen = XMLHttpRequest.prototype.open;
    var XHRsend = XMLHttpRequest.prototype.send;

    XMLHttpRequest.prototype.open = function(method, url) {
        this._sslcenterUrl = url;
        if (url && url.indexOf('LagomOrderForm') !== -1) {
            var xhr = this;
            this.addEventListener('readystatechange', function() {
                if (xhr.readyState !== 4) return;
                try {
                    var data = JSON.parse(xhr.responseText);
                    var prefix = (data.settings && data.settings.currency) ? data.settings.currency.prefix : '$';
                    var modified = false;

                    if (data.appState && data.appState.groups) {
                        data.appState.groups.forEach(function(group) {
                            if (!group.products) return;
                            group.products.forEach(function(product) {
                                var commission = sslCommissions[product.id];
                                if (commission === undefined) return;
                                modified = true;
                                if (product.pricing) {
                                    applyCommission(product.pricing, commission, prefix);
                                }
                                if (product.pricings) {
                                    Object.keys(product.pricings).forEach(function(cid) {
                                        applyCommission(product.pricings[cid], commission, prefix);
                                    });
                                }
                            });
                        });
                    }

                    if (modified) {
                        var newText = JSON.stringify(data);
                        Object.defineProperty(xhr, 'responseText', {get: function() { return newText; }});
                        Object.defineProperty(xhr, 'response',     {get: function() { return newText; }});
                    }
                } catch(e) {
                    console.log('SSLCENTER interceptor error:', e);
                }
            });
        }
        return XHRopen.apply(this, arguments);
    };

    XMLHttpRequest.prototype.send = function() {
        return XHRsend.apply(this, arguments);
    };
})();
</script>
HTML;

});
