<?php

namespace App\Services\Domain;

use App\Enums\DomainMode;
use App\Models\Domain;
use App\Models\PhpVersion;
use App\Models\User;
use App\Services\ServerNetworkInfoService;

/**
 * Choices the "create domain" form needs (PHP versions, parents, owners, server IPs, ...),
 * scoped to what the given user may see.
 */
class DomainFormOptionsService
{
    public function __construct(private readonly ServerNetworkInfoService $serverNetworkInfoService) {}

    /**
     * @return array<string, mixed>
     */
    public function forCreate(User $user): array
    {
        $isAdmin = $user->isAdmin();

        // Naming a parent or a linked domain takes the right to change it
        // (ManageableDomain). Without it there is none to offer.
        $mayRefer = $isAdmin || $user->can('domain.edit');

        return [
            'phpVersions' => PhpVersion::where('is_enabled', true)->orderBy('sort_order')->get(),
            'parentDomains' => Domain::query()
                ->whereNull('parent_domain_id')
                ->when(! $mayRefer, fn ($q) => $q->whereRaw('1 = 0'))
                ->when(! $isAdmin, fn ($q) => $q->where(function ($q) use ($user): void {
                    $q->where('owner_user_id', $user->id)
                        ->orWhereHas('authorizedUsers', fn ($q) => $q->where('user_id', $user->id));
                }))
                ->orderBy('fqdn')
                ->get(),
            'users' => $isAdmin ? User::orderBy('name')->get() : collect(),
            'server_network_ips' => $this->serverNetworkInfoService->getServerIpAddresses(),
            'wildcardCatchallExists' => Domain::where('fqdn', '*')->exists(),
            'canCreateCatchall' => $isAdmin,
            'linkableDomains' => Domain::query()
                ->when(! $mayRefer, fn ($q) => $q->whereRaw('1 = 0'))
                ->when(! $isAdmin, fn ($q) => $q->where('owner_user_id', $user->id))
                ->whereIn('mode', [DomainMode::Main->value, DomainMode::Addon->value])
                ->orderBy('fqdn')
                ->get(['id', 'fqdn', 'mode', 'root_path']),
        ];
    }
}
