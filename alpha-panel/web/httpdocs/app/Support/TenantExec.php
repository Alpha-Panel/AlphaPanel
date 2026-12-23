<?php

namespace App\Support;

use App\Models\Domain;
use App\Models\User;

/**
 * The Linux account a domain's own code runs under when the panel starts it:
 * artisan, composer, npm, cron jobs and supervisor programs.
 *
 * All of these execute whatever the site owner uploaded (composer plugins and
 * scripts, npm lifecycle scripts, service providers) inside containers that
 * every tenant shares. They therefore run as the domain's tenant account and
 * never as the container's root. The only exception is a panel admin working on
 * a domain that has no FTP user yet.
 */
final class TenantExec
{
    /**
     * Account for a command started by $actor: the domain's own FTP user, or the
     * parent domain's for a subdomain.
     *
     * Null means "the container default", i.e. root, and is only returned for a
     * panel admin. Anyone else gets a 422 asking for an FTP user first.
     */
    public static function userFor(Domain $domain, ?User $actor): ?string
    {
        try {
            $username = self::accountOf($domain);
        } catch (\RuntimeException) {
            abort(422, __('The FTP username of this domain is a system account name. Rename the FTP user first.'));
        }

        if ($username === null && $actor?->isAdmin() !== true) {
            abort(422, __('This domain has no FTP user yet. Create one first: its commands must not run as root.'));
        }

        return $username;
    }

    /**
     * The tenant account of the domain, or null when it has none.
     *
     * @throws \RuntimeException when the stored name is a system account name
     */
    public static function accountOf(Domain $domain): ?string
    {
        $domain->loadMissing(['ftpUser', 'parentDomain.ftpUser']);

        $username = $domain->getEffectiveFtpUsername();

        if ($username === null || $username === '') {
            return null;
        }

        if (SystemAccount::isPrivilegedOrAmbiguous($username)) {
            throw new \RuntimeException("The FTP username of {$domain->fqdn} is a system account name.");
        }

        return $username;
    }
}
