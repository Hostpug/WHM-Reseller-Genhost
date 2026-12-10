<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * Reseller settings inside WHM's Add/Edit Package page (a cPanel package
 * extension). An account created on, or moved to, a package with a reseller
 * type becomes that type of reseller automatically (see Hooks).
 *
 * WHM stores the values in the package file as plain key=value lines. They
 * are checked twice: when the package is saved (Packages::verify_input_data)
 * and again, against the creator's own rights and limits, when they are used.
 */
final class PackageExt
{
    public const NAME = 'genhost_reseller';

    /** Package keys and their defaults. Empty limit = unlimited. */
    public const DEFAULTS = [
        'ghr_tier'          => 'none',
        'ghr_master_limit'  => '',
        'ghr_whm_limit'     => '',
        'ghr_cpanel_limit'  => '',
        'ghr_disk_mb'       => '',
        'ghr_bw_mb'         => '',
        'ghr_oversell_disk' => '0',
        'ghr_oversell_bw'   => '0',
        'ghr_acl'           => '',
    ];

    private const LIMIT_MAP = [
        'master_limit' => 'ghr_master_limit',
        'whm_limit'    => 'ghr_whm_limit',
        'cpanel_limit' => 'ghr_cpanel_limit',
        'disk_mb'      => 'ghr_disk_mb',
        'bw_mb'        => 'ghr_bw_mb',
    ];

    public static function dir(): string
    {
        return Config::packageDir() . '/extensions';
    }

    /**
     * Writes the extension files. The template lists who is Alpha and Master,
     * so it is rewritten whenever that changes (and by the 15-minute job).
     *
     * @param array<string,mixed> $state
     */
    public static function sync(array $state): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return;
        }
        $defaults = '';
        foreach (self::DEFAULTS as $k => $v) {
            $defaults .= "$k=$v\n";
        }
        $defaults .= "_NAME=GenHost Reseller Settings\n";
        self::put($dir . '/' . self::NAME, $defaults);
        self::put($dir . '/' . self::NAME . '.tt2', self::template($state));
    }

    private static function put(string $file, string $content): void
    {
        if (is_file($file) && (string)file_get_contents($file) === $content) {
            return;
        }
        $tmp = $file . '.tmp' . bin2hex(random_bytes(3));
        if (@file_put_contents($tmp, $content) !== false) {
            @chmod($tmp, 0644);
            @rename($tmp, $file);
        }
    }

    /** Usernames and ACL names are restricted to [A-Za-z0-9_.-], so they are safe inside TT quotes. */
    private static function ttList(array $names): string
    {
        $out = [];
        foreach ($names as $n) {
            $n = (string)$n;
            if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $n)) {
                $out[] = "'" . $n . "'";
            }
        }
        return '[ ' . implode(', ', $out) . ' ]';
    }

    /** @param array<string,mixed> $state */
    private static function template(array $state): string
    {
        $alpha = [];
        $master = [];
        foreach ((array)$state['resellers'] as $u => $r) {
            if (($r['tier'] ?? '') === 'alpha') {
                $alpha[] = $u;
            } elseif (($r['tier'] ?? '') === 'master') {
                $master[] = $u;
            }
        }
        $acls = [];
        foreach (Acl::lists() as $n) {
            if (empty($state['settings']['deny_root_acl']) || !in_array('all', Acl::privileges($n), true)) {
                $acls[] = $n;
            }
        }
        $tpl = <<<'TT'
[%# Written by GenHost Reseller Manager. Do not edit: it is rewritten automatically. %]
[% SET ghr_me = Whostmgr.template_vars.remote_user %]
[% SET ghr_alpha = @ALPHA@ %]
[% SET ghr_master = @MASTER@ %]
[% SET ghr_acls = @ACLS@ %]
[% SET ghr_role = 'none' %]
[% IF Whostmgr.hasroot() %][% ghr_role = 'root' %][% ELSE %]
[% FOREACH u IN ghr_master %][% IF u == ghr_me %][% ghr_role = 'master' %][% END %][% END %]
[% FOREACH u IN ghr_alpha %][% IF u == ghr_me %][% ghr_role = 'alpha' %][% END %][% END %]
[% END %]
[% IF ghr_role == 'none' %]
<p>Reseller settings are available to root and to Alpha and Master resellers.</p>
<input type="hidden" name="ghr_tier" value="none">
[% ELSE %]
<div class="propertyEditor">
  <div class="propertyLabel">Make new accounts on this package a reseller</div>
  <div class="propertyValue" id="ghr-tiers">
    <label><input type="radio" name="ghr_tier" value="none"[% IF data.defaults.ghr_tier != 'whm' && data.defaults.ghr_tier != 'master' && data.defaults.ghr_tier != 'alpha' %] checked[% END %]> No</label><br>
    <label><input type="radio" name="ghr_tier" value="whm"[% IF data.defaults.ghr_tier == 'whm' %] checked[% END %]> WHM reseller</label><br>
    [% IF ghr_role == 'root' || ghr_role == 'alpha' %]
    <label><input type="radio" name="ghr_tier" value="master"[% IF data.defaults.ghr_tier == 'master' %] checked[% END %]> Master reseller</label><br>
    [% END %]
    [% IF ghr_role == 'root' %]
    <label><input type="radio" name="ghr_tier" value="alpha"[% IF data.defaults.ghr_tier == 'alpha' %] checked[% END %]> Alpha reseller</label><br>
    [% END %]
  </div>
</div>
<div class="propertyEditor ghr-f ghr-alpha">
  <div class="propertyLabel"><label for="ghr_master_limit">Master reseller limit</label></div>
  <div class="propertyValue"><input type="text" inputmode="numeric" id="ghr_master_limit" name="ghr_master_limit" value="[% data.defaults.ghr_master_limit | html %]" placeholder="Unlimited"></div>
</div>
<div class="propertyEditor ghr-f ghr-alpha ghr-master">
  <div class="propertyLabel"><label for="ghr_whm_limit">WHM reseller limit</label></div>
  <div class="propertyValue"><input type="text" inputmode="numeric" id="ghr_whm_limit" name="ghr_whm_limit" value="[% data.defaults.ghr_whm_limit | html %]" placeholder="Unlimited"></div>
</div>
<div class="propertyEditor ghr-f ghr-alpha ghr-master ghr-whm">
  <div class="propertyLabel"><label for="ghr_cpanel_limit">cPanel account limit (whole branch)</label></div>
  <div class="propertyValue"><input type="text" inputmode="numeric" id="ghr_cpanel_limit" name="ghr_cpanel_limit" value="[% data.defaults.ghr_cpanel_limit | html %]" placeholder="Unlimited"></div>
</div>
<div class="propertyEditor ghr-f ghr-alpha ghr-master ghr-whm">
  <div class="propertyLabel"><label for="ghr_disk_mb">Disk limit in MB (whole branch)</label></div>
  <div class="propertyValue"><input type="text" inputmode="numeric" id="ghr_disk_mb" name="ghr_disk_mb" value="[% data.defaults.ghr_disk_mb | html %]" placeholder="Unlimited"></div>
</div>
<div class="propertyEditor ghr-f ghr-alpha ghr-master ghr-whm">
  <div class="propertyLabel"><label for="ghr_bw_mb">Bandwidth limit in MB (whole branch)</label></div>
  <div class="propertyValue"><input type="text" inputmode="numeric" id="ghr_bw_mb" name="ghr_bw_mb" value="[% data.defaults.ghr_bw_mb | html %]" placeholder="Unlimited"></div>
</div>
<div class="propertyEditor ghr-f ghr-alpha ghr-master ghr-whm">
  <div class="propertyLabel">Overselling</div>
  <div class="propertyValue">
    <label><input type="checkbox" name="ghr_oversell_disk" value="1"[% IF data.defaults.ghr_oversell_disk == '1' %] checked[% END %]> Allow disk overselling</label><br>
    <label><input type="checkbox" name="ghr_oversell_bw" value="1"[% IF data.defaults.ghr_oversell_bw == '1' %] checked[% END %]> Allow bandwidth overselling</label>
  </div>
</div>
[% IF ghr_role == 'root' %]
<div class="propertyEditor ghr-f ghr-alpha ghr-master ghr-whm">
  <div class="propertyLabel"><label for="ghr_acl">ACL list</label></div>
  <div class="propertyValue"><select id="ghr_acl" name="ghr_acl"><option value="">Default from plugin settings</option>
  [% FOREACH a IN ghr_acls %]<option value="[% a | html %]"[% IF data.defaults.ghr_acl == a %] selected[% END %]>[% a | html %]</option>[% END %]
  </select></div>
</div>
[% ELSE %]
<input type="hidden" name="ghr_acl" value="">
[% END %]
<p style="color:#64748b">Checked again when an account is created: the creator can only give what it is allowed to, within its own limits.</p>
<script>
(function () {
  function show() {
    var c = document.querySelector('input[name="ghr_tier"]:checked'), t = c ? c.value : 'none';
    var rows = document.querySelectorAll('.ghr-f');
    for (var i = 0; i < rows.length; i++) { rows[i].style.display = rows[i].classList.contains('ghr-' + t) ? '' : 'none'; }
  }
  var r = document.querySelectorAll('input[name="ghr_tier"]');
  for (var i = 0; i < r.length; i++) { r[i].addEventListener('change', show); }
  show();
})();
</script>
[% END %]
TT;
        return str_replace(['@ALPHA@', '@MASTER@', '@ACLS@'], [self::ttList($alpha), self::ttList($master), self::ttList($acls)], $tpl);
    }

    /**
     * The extension values of a package, or null if it has none (or no type).
     * @return array<string,string>|null
     */
    public static function readPlan(string $plan): ?array
    {
        if ($plan === '' || strlen($plan) > 128 || strpbrk($plan, "/\\\0") !== false || $plan[0] === '.') {
            return null;
        }
        $file = Config::packageDir() . '/' . $plan;
        if (!is_file($file)) {
            return null;
        }
        $vals = [];
        foreach ((array)file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $pos = strpos((string)$line, '=');
            if ($pos !== false) {
                $vals[substr((string)$line, 0, $pos)] = substr((string)$line, $pos + 1);
            }
        }
        $exts = (string)($vals['_PACKAGE_EXTENSIONS'] ?? ($vals['_package_extensions'] ?? ''));
        if (!in_array(self::NAME, preg_split('/\s+/', trim($exts)) ?: [], true)) {
            return null;
        }
        $out = [];
        foreach (self::DEFAULTS as $k => $d) {
            $out[$k] = trim((string)($vals[$k] ?? $d));
        }
        return in_array($out['ghr_tier'], Validate::TIERS, true) ? $out : null;
    }

    /**
     * Checks values posted from the package form. Returns the problem, or null.
     * @param array<string,mixed> $data
     */
    public static function invalid(array $data): ?string
    {
        $tier = (string)($data['ghr_tier'] ?? 'none');
        if ($tier !== 'none' && !in_array($tier, Validate::TIERS, true)) {
            return 'Reseller type must be none, WHM, Master or Alpha.';
        }
        foreach (self::LIMIT_MAP as $k => $field) {
            try {
                Validate::limit((string)($data[$field] ?? ''), Hierarchy::LIMIT_LABELS[$k]);
            } catch (UserError $e) {
                return $e->getMessage();
            }
        }
        foreach (['ghr_oversell_disk', 'ghr_oversell_bw'] as $k) {
            if (!in_array((string)($data[$k] ?? '0'), ['0', '1', ''], true)) {
                return 'Overselling must be on or off.';
            }
        }
        $acl = (string)($data['ghr_acl'] ?? '');
        if ($acl !== '') {
            try {
                Validate::aclName($acl);
            } catch (UserError $e) {
                return $e->getMessage();
            }
        }
        return null;
    }

    /**
     * Form-style fields for Service::create, from package values.
     * @param array<string,string> $ext
     * @return array<string,string>
     */
    public static function toFields(array $ext): array
    {
        $f = [
            'tier'          => $ext['ghr_tier'],
            'acl'           => $ext['ghr_acl'],
            'oversell_disk' => $ext['ghr_oversell_disk'] === '1' ? '1' : '',
            'oversell_bw'   => $ext['ghr_oversell_bw'] === '1' ? '1' : '',
        ];
        foreach (self::LIMIT_MAP as $k => $field) {
            $f[$k] = $ext[$field];
        }
        return $f;
    }
}
