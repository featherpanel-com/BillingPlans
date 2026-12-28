<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Addons\billingplans\Services;

use App\App;
use App\Chat\Node;
use App\Chat\Server;
use App\Chat\VmInstance;
use App\Services\Wings\Wings;
use App\Helpers\WingsUrlHelper;
use App\Services\Vm\VmInstanceUtil;
use App\Plugins\Events\Events\ServerEvent;
use Symfony\Component\HttpFoundation\Request;
use App\Addons\billingplans\Chat\Subscription;
use Symfony\Component\HttpFoundation\Response;
use App\Controllers\Admin\VmInstancesController;

/**
 * Applies the resources of a new plan to the server or VDS behind a subscription.
 *
 * The installed software is never changed: a different spell or VM template on the new plan
 * would need a reinstall and wipe the customer's data.
 */
class PlanChangeService
{
    /**
     * Resources a plan includes before any slider extras. Enabled sliders start at their base value.
     *
     * @return array{plan: array<string, mixed>, custom_resources: array<string, float>}
     */
    public static function withBaseResources(array $plan): array
    {
        $sliders = self::decode($plan['slider_config'] ?? null);
        $custom = [];
        foreach ($sliders as $key => $config) {
            if (is_array($config) && !empty($config['enabled'])) {
                $custom[$key] = (float) ($config['base'] ?? 0);
                $plan[$key] = $custom[$key];
            }
        }

        return ['plan' => $plan, 'custom_resources' => $custom];
    }

    /**
     * Price a plan change for the time left in the current billing period. The renewal date stays,
     * otherwise switching plans shortly before it would hand out a new period.
     *
     * @return array{credits_delta: int, next_renewal_at: string, overdue: bool}
     */
    public static function quote(
        array $subscription,
        int $oldTotal,
        int $oldPeriodDays,
        int $newTotal,
        int $newPeriodDays,
        ?int $now = null,
    ): array {
        $now ??= time();
        $oldPeriodDays = max(1, $oldPeriodDays);
        $newPeriodDays = max(1, $newPeriodDays);

        // Without a renewal date there is no running period, so the change starts one.
        $renewsAt = strtotime((string) ($subscription['next_renewal_at'] ?? '')) ?: $now + $newPeriodDays * 86400;
        $daysLeft = max(0, $renewsAt - $now) / 86400;
        $perDay = $newTotal / $newPeriodDays - $oldTotal / $oldPeriodDays;

        $delta = 0;
        if ($perDay > 0) {
            $delta = (int) ceil(round($perDay * $daysLeft, 6));
        } elseif ($newTotal < $oldTotal) {
            // A longer period is cheaper per day but only once it is paid, so it earns no refund.
            // An extended first period was not paid by the day either: refund one period at most.
            $delta = -(int) floor(round(-$perDay * min($daysLeft, $oldPeriodDays), 6));
        }

        return [
            'credits_delta' => $delta,
            'next_renewal_at' => date('Y-m-d H:i:s', $renewsAt),
            'overdue' => $daysLeft <= 0 && ($perDay > 0 || $newTotal > $oldTotal),
        ];
    }

    /**
     * Check that the change can be applied. Runs before any credits move.
     *
     * @return array{error: string, code: string, status: int}|null
     */
    public static function check(array $subscription, array $oldPlan, array $newPlan): ?array
    {
        $oldType = self::productType($oldPlan);
        if ($oldType !== self::productType($newPlan)) {
            return self::failure('You cannot switch between server and VDS plans.', 'PLAN_TYPE_MISMATCH', 400);
        }

        return $oldType === 'vds'
            ? self::checkVds($subscription, $oldPlan, $newPlan)
            : self::checkServer($subscription, $newPlan);
    }

    /**
     * Apply the new plan's resources.
     *
     * @return array{error: string, code: string, status: int}|null
     */
    public static function apply(array $subscription, array $oldPlan, array $newPlan, array $user): ?array
    {
        try {
            return self::productType($newPlan) === 'vds'
                ? self::applyVds($subscription, $newPlan, $user)
                : self::applyServer($subscription, $oldPlan, $newPlan, $user);
        } catch (\Throwable $e) {
            self::log()->error("BillingPlans: applying plan to subscription #{$subscription['id']} failed: " . $e->getMessage());

            return self::failure('Failed to apply the new plan to your service.', 'PLAN_APPLY_FAILED', 500);
        }
    }

    /**
     * Server columns to write for a plan change.
     *
     * @return array<string, int|string|null>
     */
    public static function serverUpdateData(array $server, array $oldPlan, array $newPlan): array
    {
        $data = [
            'memory' => (int) ($newPlan['memory'] ?? 512),
            'swap' => (int) ($newPlan['swap'] ?? 0),
            'disk' => (int) ($newPlan['disk'] ?? 1024),
            'io' => (int) ($newPlan['io'] ?? 500),
            'cpu' => (int) ($newPlan['cpu'] ?? 100),
            'allocation_limit' => !empty($newPlan['allocation_limit'])
                ? (int) $newPlan['allocation_limit']
                : null,
            'database_limit' => (int) ($newPlan['database_limit'] ?? 0),
            'backup_limit' => (int) ($newPlan['backup_limit'] ?? 0),
        ];

        // Overrides are written for the plan's own spell. An override both plans share is left alone,
        // so an image the customer picked since then survives.
        $planSpell = (int) ($newPlan['spell_id'] ?? 0);
        if ($planSpell === 0 || $planSpell === (int) ($server['spell_id'] ?? 0)) {
            foreach (['startup' => 'startup_override', 'image' => 'image_override'] as $column => $override) {
                $value = trim((string) ($newPlan[$override] ?? ''));
                if ($value !== '' && $value !== trim((string) ($oldPlan[$override] ?? ''))) {
                    $data[$column] = $value;
                }
            }
        }

        return $data;
    }

    private static function checkServer(array $subscription, array $newPlan): ?array
    {
        $uuid = trim((string) ($subscription['server_uuid'] ?? ''));
        if ($uuid === '') {
            // Plans without a spell never provision a server, so there is nothing to resize.
            return null;
        }
        $server = Server::getServerByUuid($uuid);
        if (!$server) {
            return self::failure('The server of this subscription no longer exists.', 'SERVER_NOT_FOUND', 404);
        }

        $newDisk = (int) ($newPlan['disk'] ?? 1024);
        $currentDisk = (int) ($server['disk'] ?? 0);
        if ($newDisk <= 0 || ($currentDisk > 0 && $newDisk >= $currentDisk)) {
            return null;
        }

        // Wings refuses to start a server that uses more disk than its limit.
        $usedBytes = self::usedDiskBytes($server);
        if ($usedBytes !== null && $usedBytes > $newDisk * 1024 * 1024) {
            $usedMb = (int) ceil($usedBytes / 1024 / 1024);

            return self::failure(
                "Your server uses {$usedMb} MB of disk but the selected plan only includes {$newDisk} MB. Delete some files first.",
                'DISK_USAGE_EXCEEDS_PLAN',
                400,
            );
        }

        return null;
    }

    private static function applyServer(array $subscription, array $oldPlan, array $newPlan, array $user): ?array
    {
        $uuid = trim((string) ($subscription['server_uuid'] ?? ''));
        if ($uuid === '') {
            return null;
        }
        $server = Server::getServerByUuid($uuid);
        if (!$server) {
            return self::failure('The server of this subscription no longer exists.', 'SERVER_NOT_FOUND', 404);
        }

        $data = self::serverUpdateData($server, $oldPlan, $newPlan);
        if (!Server::updateServerById((int) $server['id'], $data)) {
            return self::failure('Failed to update the server resources.', 'SERVER_UPDATE_FAILED', 500);
        }

        // The panel holds the limits and Wings reads them again on the next start,
        // so an offline node does not undo the plan change.
        try {
            $response = self::wings($server, 30)?->getServer()->syncServer($uuid);
            if ($response === null || !$response->isSuccessful()) {
                self::log()->warning("BillingPlans: server {$uuid} was resized but Wings did not sync: " . ($response?->getError() ?? 'node not found'));
            }
        } catch (\Throwable $e) {
            self::log()->warning("BillingPlans: server {$uuid} was resized but Wings did not sync: " . $e->getMessage());
        }

        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            try {
                $eventManager->emit(ServerEvent::onServerUpdated(), [
                    'server' => Server::getServerById((int) $server['id']),
                    'updated_data' => $data,
                    'updated_by' => $user,
                ]);
            } catch (\Throwable $e) {
                self::log()->warning("BillingPlans: server update event failed for {$uuid}: " . $e->getMessage());
            }
        }

        return null;
    }

    private static function checkVds(array $subscription, array $oldPlan, array $newPlan): ?array
    {
        if (!self::vmInstance($subscription)) {
            return self::failure('Your VDS is not ready yet. Try again once it has been created.', 'VDS_NOT_READY', 409);
        }
        $oldDisk = (int) (self::decode($oldPlan['vds_config'] ?? null)['disk'] ?? 10);
        $newDisk = (int) (self::decode($newPlan['vds_config'] ?? null)['disk'] ?? 10);
        if ($newDisk < $oldDisk) {
            return self::failure(
                "A VDS disk cannot be made smaller ({$oldDisk} GB to {$newDisk} GB). Choose a plan with at least {$oldDisk} GB.",
                'VDS_DISK_SHRINK_NOT_SUPPORTED',
                400,
            );
        }

        return null;
    }

    private static function applyVds(array $subscription, array $newPlan, array $user): ?array
    {
        $instance = self::vmInstance($subscription);
        if (!$instance) {
            return self::failure('Your VDS is not ready yet. Try again once it has been created.', 'VDS_NOT_READY', 409);
        }
        $id = (int) $instance['id'];
        $config = self::decode($newPlan['vds_config'] ?? null);
        $controller = new VmInstancesController();

        $previous = array_filter([
            'memory' => (int) ($instance['memory'] ?? 0),
            'cpus' => (int) ($instance['cpus'] ?? 0),
            'cores' => (int) ($instance['cores'] ?? 0),
        ]);
        $previous['backup_limit'] = (int) ($instance['backup_limit'] ?? 0);

        $error = self::vdsError($controller->update(self::jsonRequest([
            'memory' => max(128, (int) ($config['memory'] ?? 512)),
            'cpus' => max(1, (int) ($config['cpus'] ?? 1)),
            'cores' => max(1, (int) ($config['cores'] ?? 1)),
            'backup_limit' => max(0, (int) ($config['backup_limit'] ?? 0)),
        ], $user), $id), $id);

        // The disk goes last because Proxmox cannot shrink it again.
        $error ??= self::growVdsDisk($controller, $instance, max(1, (int) ($config['disk'] ?? 10)), $user);

        if ($error !== null) {
            self::vdsError($controller->update(self::jsonRequest($previous, $user), $id), $id);
        }

        return $error;
    }

    private static function growVdsDisk(VmInstancesController $controller, array $instance, int $diskGb, array $user): ?array
    {
        $id = (int) $instance['id'];
        $response = $controller->getConfig(self::jsonRequest([], $user), $id);
        $error = self::vdsError($response, $id);
        if ($error !== null) {
            return $error;
        }

        $vmConfig = self::decode(self::decode($response->getContent())['data']['config'] ?? null);
        $vmType = ($instance['vm_type'] ?? 'qemu') === 'lxc' ? 'lxc' : 'qemu';
        $diskKey = VmInstanceUtil::primaryDiskKey($vmConfig, $vmType);
        $currentGb = $diskKey !== null
            ? VmInstanceUtil::diskSizeGbFromSpec((string) $vmConfig[$diskKey])
            : null;
        if ($currentGb === null) {
            return self::failure('Could not read the current disk size of your VDS.', 'VDS_DISK_UNKNOWN', 500);
        }
        if ($currentGb >= $diskGb) {
            return null;
        }

        return self::vdsError(
            $controller->resizeDisk(self::jsonRequest(['disk' => $diskKey, 'size' => $diskGb . 'G'], $user), $id),
            $id,
        );
    }

    private static function vdsError(Response $response, int $instanceId): ?array
    {
        if ($response->getStatusCode() < 400) {
            return null;
        }
        $message = (string) (self::decode($response->getContent())['message'] ?? 'unknown error');
        self::log()->error("BillingPlans: resizing VDS #{$instanceId} failed: {$message}");

        return self::failure('Failed to resize your VDS. Please contact staff.', 'VDS_UPDATE_FAILED', 500);
    }

    private static function vmInstance(array $subscription): ?array
    {
        $id = (int) ($subscription['vm_instance_id'] ?? 0);
        if ($id <= 0 && VdsProvisioningService::syncSubscription($subscription)) {
            $id = (int) (Subscription::getById((int) $subscription['id'])['vm_instance_id'] ?? 0);
        }

        return $id > 0 ? VmInstance::getById($id) : null;
    }

    private static function usedDiskBytes(array $server): ?int
    {
        try {
            $response = self::wings($server, 5)?->getServer()->getServer((string) $server['uuid']);
            if ($response === null || !$response->isSuccessful()) {
                return null;
            }
            $used = $response->getData()['utilization']['disk_bytes'] ?? null;

            return is_numeric($used) ? (int) $used : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function wings(array $server, int $timeout): ?Wings
    {
        $node = Node::getNodeById((int) $server['node_id']);

        return $node
            ? new Wings(
                $node['fqdn'],
                $node['daemonListen'],
                $node['scheme'],
                $node['daemon_token'],
                $timeout,
                WingsUrlHelper::isBehindProxy($node),
            )
            : null;
    }

    private static function jsonRequest(array $payload, array $user): Request
    {
        $request = Request::create('/', 'PATCH', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
        $request->attributes->set('user', $user);

        return $request;
    }

    private static function productType(array $plan): string
    {
        return ($plan['product_type'] ?? 'server') === 'vds' ? 'vds' : 'server';
    }

    private static function decode(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? $decoded : [];
    }

    private static function log(): \App\Logger\LoggerFactory
    {
        return App::getInstance(false, true)->getLogger();
    }

    /** @return array{error: string, code: string, status: int} */
    private static function failure(string $error, string $code, int $status): array
    {
        return ['error' => $error, 'code' => $code, 'status' => $status];
    }
}
