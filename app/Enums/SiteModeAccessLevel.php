<?php

namespace App\Enums;

enum SiteModeAccessLevel: string
{
    case PublicWithWarning = 'public_with_warning';
    case ReadOnlyDemo = 'read_only_demo';
    case AuthenticatedOnly = 'authenticated_only';
    case RoleRestricted = 'role_restricted';
    case InviteOrToken = 'invite_or_token';
    case IpWhitelistOnly = 'ip_whitelist_only';

    public function label(): string
    {
        return match ($this) {
            self::PublicWithWarning => 'Public with Warning Banner',
            self::ReadOnlyDemo => 'Read-Only Demo (Blocks Writes)',
            self::AuthenticatedOnly => 'Authenticated Users Only',
            self::RoleRestricted => 'Authorized Roles Only',
            self::InviteOrToken => 'Invite Code / Bypass Token Only',
            self::IpWhitelistOnly => 'Whitelisted IPs Only',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::PublicWithWarning => 'All visitors can browse the site while seeing a prominent environment warning banner.',
            self::ReadOnlyDemo => 'Visitors can browse with a Demo warning, while public form/write actions are blocked for non-admins.',
            self::AuthenticatedOnly => 'Only signed-in users (or bypass token holders) can access the website.',
            self::RoleRestricted => 'Only users with allowed RBAC roles (or bypass token holders) can access the website.',
            self::InviteOrToken => 'Visitors must enter a valid invite code or bypass token (or sign in as admin) to access.',
            self::IpWhitelistOnly => 'Only requests from whitelisted IP addresses/CIDRs (or admins) can access the website.',
        };
    }

    public function restrictsBrowse(): bool
    {
        return match ($this) {
            self::PublicWithWarning, self::ReadOnlyDemo => false,
            default => true,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
