<?php

namespace MGModule\SSLCENTERWHMCS\eRepository\whmcs\service;

use MGModule\SSLCENTERWHMCS\eModels\whmcs\service\SSL as Model;
use Exception;
use Illuminate\Database\Capsule\Manager as Capsule;

class SSL {

    /**
     * @param int $id
     * @return \MGModule\SSLCENTERWHMCS\eModels\whmcs\service\SSL
     */
    public function getSingle($id) {
        $model = Model::find($id);
        if (is_null($model)) {
            throw new Exception('Invalid SSL Order');
        }
        return $model;
    }

    /**
     * @param int $id
     * @return \MGModule\SSLCENTERWHMCS\eModels\whmcs\service\SSL
     */
    public function getByServiceId($id) {
        $model = Model::whereServiceId($id)->first();
        if ($model) {
            $this->syncOwner($model);
        }
        return $model;
    }

    /**
     * Keeps the SSL order on the client that owns the WHMCS service.
     * Moving a service to another client (Move Service, change of owner)
     * changes only tblhosting, so the SSL order would stay on the old client
     * and every owner check would fail with "An error occurred".
     *
     * @param \MGModule\SSLCENTERWHMCS\eModels\whmcs\service\SSL $model
     */
    private function syncOwner($model) {
        try {
            $owner = (int) Capsule::table('tblhosting')->where('id', $model->serviceid)->value('userid');
            $previous = (int) $model->userid;
            if ($owner <= 0 || $owner === $previous) {
                return;
            }

            Capsule::table('tblsslorders')->where('id', $model->id)->update(['userid' => $owner]);
            if (Capsule::schema()->hasTable('SSLCENTER_orders')) {
                Capsule::table('SSLCENTER_orders')->where('service_id', $model->serviceid)->update(['client_id' => $owner]);
            }
            $model->userid = $owner;

            $message = sprintf('SSL order moved from client #%d to client #%d, the owner of service #%d', $previous, $owner, $model->serviceid);
            logModuleCall('SSLCENTERWHMCS', 'syncOrderOwner', ['serviceId' => $model->serviceid, 'previousClient' => $previous], $message);
            (new \MGModule\SSLCENTERWHMCS\models\logs\Repository())->addLog($owner, (int) $model->serviceid, 'info', '[Owner] ' . $message);
        } catch (\Throwable $e) {
            logModuleCall('SSLCENTERWHMCS', 'syncOrderOwner', ['serviceId' => $model->serviceid], $e->getMessage());
        }
    }
    /**
     * @param int $id
     * @return \MGModule\SSLCENTERWHMCS\eModels\whmcs\service\SSL
     */
    public function getByRemoteId($id) {
        return Model::whereRemoteId($id)->first();
    } 
    /**
     * @param string $status
     * @return \MGModule\SSLCENTERWHMCS\eModels\whmcs\service\SSL
     */
    public function getBy($where, $gogetssl = false) {      
        return Model::getWhere($where, $gogetssl)->get();
    }
}
