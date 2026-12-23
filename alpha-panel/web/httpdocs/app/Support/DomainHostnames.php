<?php

namespace App\Support;

use App\Enums\MailHosting;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The host names domains answer for, and which of them a domain may still get.
 *
 * Every name becomes a site of its own in the web server configuration that
 * all domains share. Caddy refuses the whole configuration when two sites use
 * the same name, so a name is handed out only once. A name below the domain of
 * another account is refused as well: its sites, certificates and DNS zone
 * would answer for a part of that domain.
 */
final class DomainHostnames
{
    /**
     * Host names a domain with these settings answers for, in lower case and in
     * the order the web server configuration lists them. A name that is listed
     * twice is a conflict of the domain with itself and stays in the result.
     *
     * @param  array<int, mixed>|null  $aliases
     * @return list<string>
     */
    public static function served(string $fqdn, bool $wildcard, bool $wwwRedirect, ?array $aliases, bool $localMail): array
    {
        $fqdn = self::normalize($fqdn);

        // Wildcard and catch-all sites have neither redirect hosts nor aliases.
        if ($wildcard) {
            return [$fqdn];
        }

        $names = [$fqdn];

        if ($wwwRedirect && ! str_starts_with($fqdn, 'www.')) {
            $names[] = 'www.'.$fqdn;
        }

        foreach ($aliases ?? [] as $alias) {
            if (is_string($alias) && trim($alias) !== '') {
                $names[] = self::normalize($alias);
            }
        }

        // Locally hosted mail adds the two webmail redirect hosts.
        $mailHostname = self::normalize((string) config('panel.mail.hostname'));
        if ($localMail && $mailHostname !== '' && 'mail.'.$fqdn !== $mailHostname) {
            $names[] = 'mail.'.$fqdn;
            $names[] = 'webmail.'.$fqdn;
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public static function servedBy(Domain $domain): array
    {
        return self::served(
            (string) $domain->fqdn,
            $domain->isWildcard(),
            (bool) $domain->enable_www_redirect,
            is_array($domain->additional_hostnames) ? $domain->additional_hostnames : null,
            $domain->usesLocalMail(),
        );
    }

    /**
     * Host names the domain would answer for once the given input is applied.
     * A setting that the input leaves out keeps its stored value.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function servedAfter(Domain $domain, array $input): array
    {
        $aliases = array_key_exists('additional_hostnames', $input)
            ? $input['additional_hostnames']
            : $domain->additional_hostnames;

        return self::served(
            is_string($input['fqdn'] ?? null) ? $input['fqdn'] : (string) $domain->fqdn,
            $domain->isWildcard(),
            array_key_exists('enable_www_redirect', $input)
                ? filter_var($input['enable_www_redirect'], FILTER_VALIDATE_BOOLEAN)
                : (bool) $domain->enable_www_redirect,
            is_array($aliases) ? $aliases : null,
            array_key_exists('mail_hosting', $input)
                ? $input['mail_hosting'] === MailHosting::Local->value
                : $domain->usesLocalMail(),
        );
    }

    /**
     * Reasons why some of the wanted host names cannot be given to a domain.
     * Names the domain answers for already are not questioned again, so a
     * domain that predates these checks stays editable.
     *
     * @param  list<string>  $wanted  Result of served() for the requested settings.
     * @param  Domain|null  $current  The domain being changed; null for a new one.
     * @return array<string, string> Host name => message.
     */
    public static function objections(array $wanted, ?User $user, ?Domain $current = null): array
    {
        $wanted = array_map(self::normalize(...), $wanted);
        $held = $current !== null ? self::servedBy($current) : [];
        $new = array_values(array_diff(array_unique($wanted), $held));

        $objections = [];

        foreach (array_count_values($wanted) as $name => $count) {
            if ($count > 1) {
                $objections[(string) $name] = __('The host name :host is listed more than once.', ['host' => $name]);
            }
        }

        if ($new === []) {
            return $objections;
        }

        $domains = Domain::query()->get([
            'id', 'fqdn', 'mode', 'parent_domain_id', 'owner_user_id',
            'enable_www_redirect', 'additional_hostnames', 'mail_hosting',
        ]);

        foreach (self::taken($new, $domains, $current) as $name) {
            $objections[$name] ??= __('The host name :host is already in use.', ['host' => $name]);
        }

        if ($user !== null && ! $user->isAdmin()) {
            foreach (self::foreign($new, $domains, $user) as $name) {
                $objections[$name] ??= __('The host name :host belongs to a domain of another account.', ['host' => $name]);
            }
        }

        return $objections;
    }

    /**
     * Names that are reserved for a system service or served by another domain.
     *
     * @param  list<string>  $names
     * @param  Collection<int, Domain>  $domains
     * @return list<string>
     */
    private static function taken(array $names, Collection $domains, ?Domain $current): array
    {
        $inUse = array_fill_keys(
            array_map(self::normalize(...), (array) config('panel.system_reserved_domains', [])),
            true,
        );

        foreach ($domains as $domain) {
            if ($current !== null && $domain->is($current)) {
                continue;
            }

            foreach (self::servedBy($domain) as $name) {
                $inUse[$name] = true;
            }
        }

        return array_values(array_filter($names, fn (string $name): bool => isset($inUse[$name])));
    }

    /**
     * Names that lie at or below a domain the user may not change. The closest
     * domain above a name decides, so a user keeps the names below a domain of
     * their own even when a domain further up belongs to somebody else.
     *
     * @param  list<string>  $names
     * @param  Collection<int, Domain>  $domains
     * @return list<string>
     */
    private static function foreign(array $names, Collection $domains, User $user): array
    {
        $byName = [];
        foreach ($domains as $domain) {
            $name = self::withoutWildcard(self::normalize((string) $domain->fqdn));
            if ($name !== '' && $name !== '*') {
                $byName[$name] ??= $domain;
            }
        }

        $foreign = [];

        foreach ($names as $name) {
            $labels = explode('.', self::withoutWildcard($name));

            // From the name itself up to its second-level name; a bare TLD is nobody's domain.
            for ($i = 0; $i < count($labels) - 1; $i++) {
                $above = $byName[implode('.', array_slice($labels, $i))] ?? null;

                if ($above !== null) {
                    if ($user->cannot('update', $above)) {
                        $foreign[] = $name;
                    }

                    break;
                }
            }
        }

        return $foreign;
    }

    private static function normalize(string $name): string
    {
        return strtolower(trim($name));
    }

    private static function withoutWildcard(string $name): string
    {
        return str_starts_with($name, '*.') ? substr($name, 2) : $name;
    }
}
