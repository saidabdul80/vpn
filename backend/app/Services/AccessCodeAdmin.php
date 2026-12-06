<?php

namespace App\Services;

use App\Exceptions\ConflictException;
use App\Models\AccessCode;
use App\Models\AdminUser;
use App\Models\Device;

/** Admin operations on access codes, shared by the admin API and the dashboard. */
class AccessCodeAdmin
{
    public const ACTIONS = ['suspend', 'unsuspend', 'revoke', 'regenerate'];

    public function __construct(private AccessCodes $codes, private Connections $connections) {}

    /**
     * Create one or many codes. The plain codes are returned only here.
     *
     * @return list<array{id:int,label:string,code:string,device_limit:int,expires_at:mixed}>
     */
    public function createMany(array $data, AdminUser $by): array
    {
        $count = (int) ($data['count'] ?? 1);
        $created = [];
        for ($i = 0; $i < $count; $i++) {
            $label = $count > 1 ? $data['label'].' #'.($i + 1) : $data['label'];
            [$code, $plain] = $this->codes->create(['label' => $label] + $data, $by);
            Audit::log($by, 'access_code.created', $code);
            $created[] = ['id' => $code->id, 'label' => $code->label, 'code' => $plain,
                'device_limit' => $code->device_limit, 'expires_at' => $code->expires_at?->toIso8601String()];
        }

        return $created;
    }

    public function update(AccessCode $code, array $data, AdminUser $by): AccessCode
    {
        $code->fill($data)->save();
        if ($code->status === 'expired' && ($code->expires_at === null || $code->expires_at->isFuture())) {
            $code->forceFill(['status' => 'active'])->save();
        }
        Audit::log($by, 'access_code.updated', $code, array_keys($data));

        return $code;
    }

    /** @return array{status:string, code?:string} "code" is set only for regenerate (show it once). */
    public function perform(AccessCode $code, string $action, AdminUser $by): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException("Unknown action $action");
        }
        $result = [];
        switch ($action) {
            case 'suspend':
            case 'revoke':
                $this->ensure($code->status !== 'revoked', 'Code is revoked.');
                $this->connections->deactivateCode($code, $action === 'suspend' ? 'suspended' : 'revoked');
                break;
            case 'unsuspend':
                $this->ensure($code->status === 'suspended', 'Code is not suspended.');
                $code->forceFill(['status' => 'active'])->save();
                break;
            case 'regenerate':
                $this->ensure($code->status !== 'revoked', 'Code is revoked.');
                $this->connections->deactivateCode($code, $code->status === 'suspended' ? 'suspended' : 'active');
                $result['code'] = $this->codes->regenerate($code);
                break;
        }
        Audit::log($by, 'access_code.'.$action, $code);

        return $result + ['status' => $code->fresh()->status];
    }

    public function revokeDevice(Device $device, AdminUser $by): void
    {
        $this->connections->revokeDevice($device);
        Audit::log($by, 'device.revoked', $device);
    }

    private function ensure(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new ConflictException($message);
        }
    }
}
