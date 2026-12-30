<?php
declare(strict_types=1);

namespace CertMock\Util;

/** ドメイン名まわりの判定。 */
final class Names
{
    /** ドメイン認証メールの宛先として使えるローカル部（CA/Browser Forum Baseline Requirements 3.2.2.4.4） */
    public const DCV_MAILBOXES = ['admin', 'administrator', 'hostmaster', 'postmaster', 'webmaster'];

    /** 国別 TLD の下で公的なサフィックスとして使われるラベル（co.jp, com.au など） */
    private const SECOND_LEVEL = [
        'ac', 'ad', 'co', 'com', 'ed', 'edu', 'go', 'gob', 'gov', 'gr', 'gv', 'id', 'lg', 'ltd', 'me', 'mil',
        'ne', 'net', 'nhs', 'or', 'org', 'plc', 'sch',
    ];

    /** 都道府県型・地域型 JP ドメイン */
    private const JP_REGIONS = [
        'aichi', 'akita', 'aomori', 'chiba', 'ehime', 'fukui', 'fukuoka', 'fukushima', 'gifu', 'gunma', 'hiroshima',
        'hokkaido', 'hyogo', 'ibaraki', 'ishikawa', 'iwate', 'kagawa', 'kagoshima', 'kanagawa', 'kochi', 'kumamoto',
        'kyoto', 'mie', 'miyagi', 'miyazaki', 'nagano', 'nagasaki', 'nara', 'niigata', 'oita', 'okayama', 'okinawa',
        'osaka', 'saga', 'saitama', 'shiga', 'shimane', 'shizuoka', 'tochigi', 'tokushima', 'tokyo', 'tottori',
        'toyama', 'wakayama', 'yamagata', 'yamaguchi', 'yamanashi',
    ];

    public static function isIp(string $name): bool
    {
        return filter_var($name, FILTER_VALIDATE_IP) !== false;
    }

    public static function isPublicIp(string $name): bool
    {
        return filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function isWildcard(string $name): bool
    {
        return strncmp($name, '*.', 2) === 0;
    }

    public static function withoutWildcard(string $name): string
    {
        return self::isWildcard($name) ? substr($name, 2) : $name;
    }

    /** 公開 DNS で使える FQDN か（ワイルドカードは含まない。国際化ドメインは Punycode で渡すこと）。 */
    public static function isFqdn(string $name): bool
    {
        return strlen($name) <= 253
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/iD', $name) === 1;
    }

    /** 社内ネットワークで使うサーバーの名前として扱えるか（server01 など。公開 DNS では使えない _ も認める）。 */
    public static function isHostName(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^[a-z0-9_-]{1,63}(?:\.[a-z0-9_-]{1,63})*$/iD', $name) === 1;
    }

    /**
     * レジストリに登録される単位のドメイン（www.example.co.jp → example.co.jp）。
     * 本物は Public Suffix List で判定するが、モックでは主要な形だけを見分ける。
     */
    public static function registeredDomain(string $name): string
    {
        $labels = explode('.', strtolower(self::withoutWildcard($name)));
        $count = count($labels);
        if ($count <= 2) {
            return implode('.', $labels);
        }
        [$second, $tld] = array_slice($labels, -2);
        $isSuffix = strlen($tld) === 2
            && (in_array($second, self::SECOND_LEVEL, true) || ($tld === 'jp' && in_array($second, self::JP_REGIONS, true)));
        return implode('.', array_slice($labels, $isSuffix ? -3 : -2));
    }

    /**
     * ドメイン認証メールの宛先候補。キーはドメインの階層（example.com なら 2）。
     *
     * @return array<int,array<int,string>>
     */
    public static function dcvEmails(string $name): array
    {
        $labels = explode('.', strtolower(self::withoutWildcard($name)));
        $emails = [];
        $lowest = min(count($labels), max(2, substr_count(self::registeredDomain($name), '.') + 1));
        for ($level = $lowest; $level <= count($labels); $level++) {
            $domain = implode('.', array_slice($labels, -$level));
            foreach (self::DCV_MAILBOXES as $mailbox) {
                $emails[$level][] = $mailbox . '@' . $domain;
            }
        }
        return $emails;
    }

    public static function isDcvEmail(string $email, string $name): bool
    {
        return in_array(strtolower($email), array_merge(...array_values(self::dcvEmails($name))), true);
    }

    /** ISO 3166-1 alpha-2 の国コードか。 */
    public static function isCountry(string $code): bool
    {
        $codes = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW '
            . 'BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ '
            . 'FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ '
            . 'IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH '
            . 'MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL '
            . 'PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD '
            . 'TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
        return strlen($code) === 2 && strpos(" $codes ", ' ' . strtoupper($code) . ' ') !== false;
    }
}
