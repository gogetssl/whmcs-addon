<?php

namespace MGModule\SSLCENTERWHMCS\eHelpers;

use Illuminate\Database\Capsule\Manager as Capsule;
use MGModule\SSLCENTERWHMCS\eServices\provisioning\ConfigOptions;

class AcmeSubscription
{
    const PRODUCT_IDS = [300];

    public static function getProductIds()
    {
        return self::PRODUCT_IDS;
    }

    public static function isAcmeProductId($productId)
    {
        return in_array((int) $productId, self::PRODUCT_IDS, true);
    }

    public static function isAcmeByServiceParams(array $params)
    {
        if (isset($params['configoption1']))
        {
            return self::isAcmeProductId($params['configoption1']);
        }

        if (isset($params['pid']))
        {
            $product = Capsule::table('tblproducts')
                ->select(['configoption1'])
                ->where('id', (int) $params['pid'])
                ->first();

            return isset($product->configoption1) && self::isAcmeProductId($product->configoption1);
        }

        return false;
    }

    public static function isAcmeByServiceId($serviceId)
    {
        $service = Capsule::table('tblhosting')
            ->select(['packageid'])
            ->where('id', (int) $serviceId)
            ->first();

        if (!isset($service->packageid))
        {
            return false;
        }

        $product = Capsule::table('tblproducts')
            ->select(['configoption1'])
            ->where('id', (int) $service->packageid)
            ->first();

        return isset($product->configoption1) && self::isAcmeProductId($product->configoption1);
    }

    /**
     * Number of SANs the product itself covers, before any configurable option is bought.
     *
     * @param int    $pid     tblproducts.id
     * @param string $sanType 'single' or 'wildcard'
     *
     * @return int
     */
    public static function getIncludedSansByPid($pid, $sanType = 'single')
    {
        $column = ($sanType === 'wildcard')
            ? ConfigOptions::PRODUCT_INCLUDED_SANS_WILDCARD
            : ConfigOptions::PRODUCT_INCLUDED_SANS;

        $value = Capsule::table('tblproducts')
            ->where('id', (int) $pid)
            ->value($column);

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /**
     * Id of a SAN configurable option linked to the product, or null when the product does
     * not offer it (PRODUCT_ENABLE_SAN / PRODUCT_ENABLE_SAN_WILDCARD disabled).
     *
     * @param int    $pid        tblproducts.id
     * @param string $optionName ConfigOptions::OPTION_SANS_COUNT or OPTION_SANS_WILDCARD_COUNT
     *
     * @return int|null
     */
    public static function getSanConfigOptionIdByPid($pid, $optionName)
    {
        $id = Capsule::table('tblproductconfigoptions')
            ->join('tblproductconfiglinks', 'tblproductconfiglinks.gid', '=', 'tblproductconfigoptions.gid')
            ->where('tblproductconfiglinks.pid', (int) $pid)
            ->where('tblproductconfigoptions.optionname', 'LIKE', $optionName . '%')
            ->value('tblproductconfigoptions.id');

        return $id ? (int) $id : null;
    }

    /**
     * Total certificate capacity for an ACME product: the SANs included with the product
     * plus the SANs bought through the configurable options. This is the same
     * included + bought formula the client area enforces in getAcmeDomainLimits(), so
     * order-time validation and post-order domain management agree.
     *
     * @param int   $pid                tblproducts.id
     * @param array $configOptionValues values keyed by tblproductconfigoptions.id
     *
     * @return array 'single' and 'wildcard' totals, plus 'offered' - whether the product
     *               exposes either SAN configurable option to the customer.
     */
    public static function getSanCapacityByPid($pid, array $configOptionValues)
    {
        $singleId   = self::getSanConfigOptionIdByPid($pid, ConfigOptions::OPTION_SANS_COUNT);
        $wildcardId = self::getSanConfigOptionIdByPid($pid, ConfigOptions::OPTION_SANS_WILDCARD_COUNT);

        $singleBought = ($singleId !== null && isset($configOptionValues[$singleId]))
            ? max(0, (int) $configOptionValues[$singleId])
            : 0;

        $wildcardBought = ($wildcardId !== null && isset($configOptionValues[$wildcardId]))
            ? max(0, (int) $configOptionValues[$wildcardId])
            : 0;

        return [
            'single'   => self::getIncludedSansByPid($pid, 'single') + $singleBought,
            'wildcard' => self::getIncludedSansByPid($pid, 'wildcard') + $wildcardBought,
            'offered'  => ($singleId !== null || $wildcardId !== null),
        ];
    }

    /**
     * Price of one more year of an ACME subscription, in the client's currency, without setup fees.
     * One Time services: today's product price plus the SANs in use (domains in the subscription beyond
     * the SANs included with the product) x today's price of one SAN. A SAN slot that was bought but never
     * used costs nothing at GoGetSSL and is not renewed (see trimUnusedSans()).
     * Recurring services: their recurring amount, which WHMCS keeps up to date on upgrades.
     *
     * @param int $serviceId tblhosting.id
     *
     * @return float
     */
    public static function getRenewalAmount($serviceId)
    {
        $service = Capsule::table('tblhosting')
            ->join('tblclients', 'tblclients.id', '=', 'tblhosting.userid')
            ->where('tblhosting.id', (int) $serviceId)
            ->first(['tblhosting.packageid', 'tblhosting.amount', 'tblhosting.firstpaymentamount', 'tblhosting.billingcycle', 'tblclients.currency']);

        if (!$service)
        {
            return 0.00;
        }

        if ($service->billingcycle !== 'One Time' && $service->billingcycle !== 'Free Account')
        {
            return round((float) $service->amount, 2);
        }

        $currency = (int) $service->currency;
        $price = function ($type, $relid) use ($currency) {
            $row = Capsule::table('tblpricing')
                ->where('type', $type)
                ->where('relid', (int) $relid)
                ->where('currency', $currency)
                ->first(['monthly']);

            // One Time prices are kept in "monthly"; -1 = not offered
            return $row ? max(0.00, (float) $row->monthly) : null;
        };

        $amount = $price('product', $service->packageid);
        if ($amount === null)
        {
            // no price in the client's currency: keep what the client paid for the first order
            return round((float) $service->firstpaymentamount, 2);
        }

        $options = Capsule::table('tblhostingconfigoptions')
            ->join('tblproductconfigoptions', 'tblproductconfigoptions.id', '=', 'tblhostingconfigoptions.configid')
            ->where('tblhostingconfigoptions.relid', (int) $serviceId)
            ->where('tblproductconfigoptions.optiontype', 4)
            ->get(['tblhostingconfigoptions.configid', 'tblhostingconfigoptions.qty', 'tblproductconfigoptions.optionname']);

        $chargeable = self::getChargeableSans($serviceId);
        foreach ($options as $option)
        {
            $name = explode('|', (string) $option->optionname)[0];
            if ($name !== ConfigOptions::OPTION_SANS_COUNT && $name !== ConfigOptions::OPTION_SANS_WILDCARD_COUNT)
            {
                continue;
            }

            if ($chargeable === null)
            {
                $qty = max(0, (int) $option->qty);
            }
            else
            {
                $qty = $name === ConfigOptions::OPTION_SANS_WILDCARD_COUNT ? $chargeable['wildcard'] : $chargeable['single'];
            }
            $sub = $qty > 0
                ? (int) Capsule::table('tblproductconfigoptionssub')->where('configid', (int) $option->configid)->orderBy('sortorder')->value('id')
                : 0;
            if ($sub)
            {
                $amount += $qty * (float) $price('configoptions', $sub);
            }
        }

        return round($amount, 2);
    }

    /**
     * SANs the subscription really uses: its active domains beyond the SANs included with the product.
     *
     * @param int $serviceId tblhosting.id
     *
     * @return array|null 'single' and 'wildcard' counts; null when the module has no domain record for the
     *                    service at all (data from before this table): then all bought SANs count
     */
    public static function getChargeableSans($serviceId)
    {
        $pid    = (int) Capsule::table('tblhosting')->where('id', (int) $serviceId)->value('packageid');
        $active = ['single' => 0, 'wildcard' => 0];

        if (!Capsule::schema()->hasTable('SSLCENTER_acme_subscription_domains'))
        {
            return null;
        }

        $rows = Capsule::table('SSLCENTER_acme_subscription_domains')
            ->where('service_id', (int) $serviceId)
            ->get(['domain_type', 'status']);
        if (count($rows) === 0)
        {
            return null;
        }

        foreach ($rows as $row)
        {
            if ((string) $row->status === 'added')
            {
                $active[(string) $row->domain_type === 'wildcard' ? 'wildcard' : 'single']++;
            }
        }

        return [
            'single'   => max(0, $active['single'] - self::getIncludedSansByPid($pid, 'single')),
            'wildcard' => max(0, $active['wildcard'] - self::getIncludedSansByPid($pid, 'wildcard')),
        ];
    }

    /**
     * After a paid renewal: SAN slots the client bought but never used are not carried into the new
     * period (they were not billed either), so the service keeps exactly the SANs it uses.
     *
     * @param int $serviceId tblhosting.id
     *
     * @return string[] what was removed, e.g. ['2 single'], empty when nothing changed
     */
    public static function trimUnusedSans($serviceId)
    {
        $chargeable = self::getChargeableSans($serviceId);
        $trimmed    = [];
        if ($chargeable === null)
        {
            return $trimmed;
        }

        $options = Capsule::table('tblhostingconfigoptions')
            ->join('tblproductconfigoptions', 'tblproductconfigoptions.id', '=', 'tblhostingconfigoptions.configid')
            ->where('tblhostingconfigoptions.relid', (int) $serviceId)
            ->where('tblproductconfigoptions.optiontype', 4)
            ->get(['tblhostingconfigoptions.configid', 'tblhostingconfigoptions.qty', 'tblproductconfigoptions.optionname']);

        foreach ($options as $option)
        {
            $name = explode('|', (string) $option->optionname)[0];
            if ($name !== ConfigOptions::OPTION_SANS_COUNT && $name !== ConfigOptions::OPTION_SANS_WILDCARD_COUNT)
            {
                continue;
            }

            $wildcard = $name === ConfigOptions::OPTION_SANS_WILDCARD_COUNT;
            $keep     = $wildcard ? $chargeable['wildcard'] : $chargeable['single'];
            if ((int) $option->qty > $keep)
            {
                Capsule::table('tblhostingconfigoptions')
                    ->where('relid', (int) $serviceId)
                    ->where('configid', (int) $option->configid)
                    ->update(['qty' => $keep]);
                $trimmed[] = ((int) $option->qty - $keep) . ($wildcard ? ' wildcard' : ' single');
            }
        }

        if ($trimmed)
        {
            $message = 'ACME renewal: unused SAN slots are not renewed, removed ' . implode(', ', $trimmed);
            Whmcs::savelogActivitySSLCenter('SSLCENTER WHMCS: ' . $message . ' (service #' . (int) $serviceId . ').');
            try
            {
                $clientId = (int) Capsule::table('tblhosting')->where('id', (int) $serviceId)->value('userid');
                (new \MGModule\SSLCENTERWHMCS\models\logs\Repository())->addLog($clientId, (int) $serviceId, 'info', '[ACME] ' . $message);
            }
            catch (\Throwable $e)
            {
            }
        }

        return $trimmed;
    }

    /**
     * Service IDs of the ACME renewal items on an invoice.
     *
     * @param int $invoiceId tblinvoices.id
     *
     * @return int[]
     */
    public static function getRenewalServiceIdsOnInvoice($invoiceId)
    {
        return array_map('intval', Capsule::table('tblinvoiceitems')
            ->where('invoiceid', (int) $invoiceId)
            ->where('type', 'Hosting')
            ->where('description', 'LIKE', '%ACME Subscription Renewal')
            ->pluck('relid')
            ->all());
    }

}
