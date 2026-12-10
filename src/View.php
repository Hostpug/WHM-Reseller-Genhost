<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** What a page needs to render. */
final class Context
{
    public string $user = '';
    public bool $isRoot = false;
    public string $tier = '';
    public Hierarchy $hz;
    public string $csrf = '';
    /** @var array{0:string,1:string}|null [kind, message] */
    public ?array $flash = null;
    public Request $req;
    /** Form values to show again after a failed submit. */
    public bool $refill = false;
    public string $dataDir = '';
    /** The list to show after a successful action ('' = dashboard). */
    public string $listTier = '';
    public bool $canBackup = false;
    public bool $canTransfer = false;
}

/** HTML output. Every value from outside passes through h(). */
final class View
{
    use ViewTools;

    /** What each reseller type is for, and what it can create. */
    private const TIER_ABOUT = [
        'alpha'  => ['Top-level partner. Runs its own Master and WHM resellers.', ['Master resellers', 'WHM resellers', 'cPanel accounts']],
        'master' => ['Mid-level reseller with its own WHM resellers.', ['WHM resellers', 'cPanel accounts']],
        'whm'    => ['Standard WHM reseller.', ['cPanel accounts']],
    ];

    private const LIMIT_HINTS = [
        'master_limit' => 'Master resellers it may create',
        'whm_limit'    => 'WHM resellers it may create',
        'cpanel_limit' => 'cPanel accounts across its whole tree',
        'disk_mb'      => 'Disk space across its whole tree',
        'bw_mb'        => 'Monthly bandwidth across its whole tree',
    ];

    /** Stroke icons on a 24px grid. */
    private const ICONS = [
        'grid'     => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
        'users'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8"/><path d="M18 14.8c1.9.7 3.1 2.4 3.5 5.2"/>',
        'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4.5 20.5c1-4 4-6 7.5-6s6.5 2 7.5 6"/>',
        'userplus' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><path d="M19 8v6M16 11h6"/>',
        'userx'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><path d="M16 11h6"/>',
        'plus'     => '<path d="M12 5v14M5 12h14"/>',
        'sliders'  => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/>',
        'activity' => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
        'shield'   => '<path d="M12 3l7.5 3v5.5c0 4.6-3.1 7.9-7.5 9.5-4.4-1.6-7.5-4.9-7.5-9.5V6z"/><path d="M9 12l2 2 4-4"/>',
        'layers'   => '<path d="M12 3 2.5 8 12 13l9.5-5z"/><path d="M2.5 12.5 12 17.5l9.5-5"/><path d="M2.5 17 12 22l9.5-5"/>',
        'stack'    => '<path d="M12 3 2.5 8 12 13l9.5-5z"/><path d="M2.5 13 12 18l9.5-5"/>',
        'server'   => '<rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
        'disk'     => '<ellipse cx="12" cy="5.5" rx="8" ry="2.8"/><path d="M4 5.5v13c0 1.6 3.6 2.8 8 2.8s8-1.2 8-2.8v-13"/><path d="M4 12c0 1.6 3.6 2.8 8 2.8s8-1.2 8-2.8"/>',
        'transfer' => '<path d="M7 20V4M3 8l4-4 4 4M17 4v16M13 16l4 4 4-4"/>',
        'search'   => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
        'dots'     => '<circle cx="5" cy="12" r="1.2" fill="currentColor"/><circle cx="12" cy="12" r="1.2" fill="currentColor"/><circle cx="19" cy="12" r="1.2" fill="currentColor"/>',
        'alert'    => '<path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.2h.01"/>',
        'ok'       => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.7 2.7L16 9.8"/>',
        'err'      => '<circle cx="12" cy="12" r="9"/><path d="M9 9l6 6M15 9l-6 6"/>',
        'info'     => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5.5M12 7.8h.01"/>',
        'chevron'  => '<path d="M6 9l6 6 6-6"/>',
        'back'     => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'edit'     => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13 7l4 4"/>',
        'pause'    => '<circle cx="12" cy="12" r="9"/><path d="M10 9v6M14 9v6"/>',
        'play'     => '<circle cx="12" cy="12" r="9"/><path d="M10 8.5l5 3.5-5 3.5z"/>',
        'up'       => '<circle cx="12" cy="12" r="9"/><path d="M12 16V8M8.5 11.5 12 8l3.5 3.5"/>',
        'down'     => '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8.5 12.5 12 16l3.5-3.5"/>',
        'list'     => '<path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>',
        'lock'     => '<rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/>',
        'key'      => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>',
        'archive'  => '<rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9M10 13h4"/>',
        'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        'move'     => '<path d="M5 9l-3 3 3 3M9 5l3-3 3 3M15 19l-3 3-3-3M19 9l3 3-3 3M2 12h20M12 2v20"/>',
        'globe'    => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
        'trash'    => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
        'restore'  => '<path d="M4 12a8 8 0 1 0 2.4-5.7L4 8.5"/><path d="M4 4v4.5h4.5"/>',
    ];

    /** @var array<string,array<string,float|int>> */
    private static array $usageMemo = [];

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function render(string $view, Context $c): string
    {
        self::$usageMemo = [];
        switch ($view) {
            case 'create':
                return self::create($c);
            case 'edit':
                return self::edit($c);
            case 'tier':
                return self::tierChange($c);
            case 'remove':
                return self::remove($c);
            case 'suspend':
            case 'unsuspend':
                return self::suspend($c, $view === 'suspend');
            case 'accounts':
                return self::accounts($c);
            case 'move':
                return self::movePage($c);
            case 'backups':
                return self::backupsPage($c);
            case 'transfers':
                return self::transfersPage($c);
            case 'download':
                return self::notAllowed($c);
            case 'list':
                $t = $c->listTier !== '' ? $c->listTier : $c->req->get('tier');
                return self::listPage($c, $t);
            case 'settings':
                return $c->isRoot ? self::settings($c) : self::dashboard($c);
            case 'log':
                return $c->isRoot ? self::log($c) : self::dashboard($c);
            default:
                return self::dashboard($c);
        }
    }

    // ---------------------------------------------------------------- layout

    /**
     * @param array{sub?:string,back?:string,actions?:string,tab?:string} $o
     */
    private static function layout(Context $c, string $title, string $body, array $o = []): string
    {
        $tab  = $o['tab'] ?? 'dashboard';
        $tabs = [['dashboard', 'app.cgi', 'grid', 'Dashboard']];
        foreach (self::visibleTiers($c) as $t) {
            $tabs[] = ['list-' . $t, 'app.cgi?view=list&amp;tier=' . $t, self::tierIcon($t), Hierarchy::TIER_NAMES[$t] . ' Resellers'];
        }
        $tabs[] = ['move', 'app.cgi?view=move', 'move', 'Move accounts'];
        if ($c->canBackup) {
            $tabs[] = ['backups', 'app.cgi?view=backups', 'archive', 'Backups'];
        }
        if ($c->canTransfer) {
            $tabs[] = ['transfers', 'app.cgi?view=transfers', 'globe', 'Transfers'];
        }
        if ($c->isRoot) {
            $tabs[] = ['settings', 'app.cgi?view=settings', 'sliders', 'Settings'];
            $tabs[] = ['log', 'app.cgi?view=log', 'activity', 'Activity log'];
        }
        $nav = '';
        foreach ($tabs as $t) {
            $nav .= '<a href="' . $t[1] . '"' . ($t[0] === $tab ? ' class="on" aria-current="page"' : '') . '>' . self::icon($t[2]) . $t[3] . '</a>';
        }
        $role = $c->isRoot ? 'Root administrator' : Hierarchy::TIER_NAMES[$c->tier] . ' reseller';
        $cls  = $c->isRoot ? 't-root' : 't-' . $c->tier;

        $head = '<div class="ph"><div>'
            . (!empty($o['back']) ? '<a class="back" href="' . $o['back'] . '">' . self::icon('back') . 'Back</a>' : '')
            . '<h1>' . self::h($title) . '</h1>'
            . (isset($o['sub']) && $o['sub'] !== '' ? '<p>' . $o['sub'] . '</p>' : '')
            . '</div>' . (isset($o['actions']) ? '<div class="pa">' . $o['actions'] . '</div>' : '') . '</div>';

        return self::page($title,
            '<header class="top"><a class="brand" href="app.cgi"><span class="mark">G</span><span><b>GenHost</b><small>Reseller Manager</small></span></a>'
            . '<div class="who"><span><b>' . self::h($c->user) . '</b><small>' . self::h($role) . '</small></span>' . self::avatar($c->user, $cls) . '</div></header>'
            . '<nav class="tabs" aria-label="Sections">' . $nav . '</nav>'
            . '<main>' . $head . self::flash($c) . $body . '</main>'
            . '<footer class="foot"><span>' . self::h(Config::APP_NAME) . ' · Version ' . self::h(Config::VERSION) . '</span>'
            . '<a href="' . self::h(self::refreshUrl($c)) . '">Refresh server data</a></footer>');
    }

    /** The current page, read fresh from WHM instead of the short cache. */
    private static function refreshUrl(Context $c): string
    {
        $q = [];
        foreach (['view', 'tier', 'user', 'to'] as $k) {
            $v = $c->listTier !== '' && $k === 'tier' ? $c->listTier : $c->req->get($k);
            if ($v !== '') {
                $q[$k] = $v;
            }
        }
        if ($c->listTier !== '') {
            $q['view'] = 'list';
        }
        $q['refresh'] = '1';
        return 'app.cgi?' . http_build_query($q);
    }

    public static function page(string $title, string $body): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
            . self::h($title) . ' · ' . self::h(Config::APP_NAME) . '</title><style>' . self::css() . '</style></head><body>' . $body
            . '<script>' . self::js() . '</script></body></html>';
    }

    /** A page shown before or without a logged-in context (errors, refusals). */
    public static function message(string $title, string $text): string
    {
        return self::page($title, '<div class="solo"><div class="card"><div class="card-b">'
            . '<div class="ic big t-err">' . self::icon('lock') . '</div><h1>' . self::h($title) . '</h1><p>' . self::h($text) . '</p></div></div>'
            . '<p class="solo-f">' . self::h(Config::APP_NAME) . '</p></div>');
    }

    private static function flash(Context $c): string
    {
        if (!$c->flash) {
            return '';
        }
        $ok = $c->flash[0] === 'ok';
        return '<div class="msg ' . ($ok ? 'ok' : 'err') . '" role="' . ($ok ? 'status' : 'alert') . '">' . self::icon($ok ? 'ok' : 'err')
            . '<span class="msg-t">' . self::h($c->flash[1]) . '</span></div>';
    }

    private static function css(): string
    {
        return <<<'CSS'
:root{--ink:#0f172a;--tx:#334155;--mu:#64748b;--fa:#94a3b8;--bd:#e2e8f0;--bd2:#cbd5e1;--ln:#eef2f6;--bg:#f4f6fa;--sf:#fff;--sf2:#f8fafc;--brand:#c9301f;--navy:#23272e;--navy2:#373b42;--ok:#15803d;--oks:#dcfce7;--err:#b91c1c;--errs:#fee2e2;--r:12px;--sh:0 1px 2px rgba(15,23,42,.04),0 1px 3px rgba(15,23,42,.05)}
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;background:var(--bg);color:var(--tx);font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;-webkit-font-smoothing:antialiased}
a{color:inherit}.i{width:18px;height:18px;flex:none}.mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px}.mu{color:var(--mu)}.nw{white-space:nowrap}
.top{display:flex;align-items:center;justify-content:space-between;gap:16px;background:var(--navy);padding:0 28px;height:64px}
.brand{display:flex;align-items:center;gap:12px;text-decoration:none}
.mark{width:36px;height:36px;border-radius:10px;background:var(--brand);display:grid;place-items:center;font-weight:800;font-size:18px;color:#fff;box-shadow:inset 0 -2px 0 rgba(0,0,0,.18)}
.brand b,.who b{display:block;color:#fff;font-size:15px;letter-spacing:-.01em;line-height:1.25}.brand small,.who small{display:block;color:#9ca3af;font-size:12px;line-height:1.3}
.who{display:flex;align-items:center;gap:12px;text-align:right}.who b{font-size:13.5px}
.tabs{display:flex;gap:6px;background:var(--sf);border-bottom:1px solid var(--bd);padding:0 28px;overflow-x:auto}
.tabs a{display:flex;align-items:center;gap:8px;padding:15px 12px 13px;color:var(--mu);text-decoration:none;font-weight:600;font-size:13.5px;border-bottom:2px solid transparent;white-space:nowrap}
.tabs a .i{width:17px;height:17px}.tabs a:hover{color:var(--ink)}.tabs a.on{color:var(--ink);border-bottom-color:var(--brand)}.tabs a.on .i{color:var(--brand)}
main{max-width:1320px;margin:0 auto;padding:30px 28px 8px}
.ph{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:24px}
.ph p{margin:6px 0 0;color:var(--mu);max-width:720px}
.back{display:inline-flex;align-items:center;gap:6px;color:var(--mu);font-size:13px;font-weight:600;text-decoration:none;margin-bottom:10px}.back:hover{color:var(--ink)}.back .i{width:16px;height:16px}
h1{margin:0;font-size:24px;line-height:1.25;letter-spacing:-.02em;color:var(--ink);font-weight:700}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;height:38px;padding:0 16px;border-radius:8px;border:1px solid transparent;font:inherit;font-weight:600;font-size:13.5px;cursor:pointer;text-decoration:none;white-space:nowrap;transition:background .15s,border-color .15s,box-shadow .15s}
.btn .i{width:16px;height:16px}.btn.pri{background:var(--navy);color:#fff}.btn.pri:hover{background:#111418}
.btn.sec{background:var(--sf);border-color:var(--bd2);color:var(--ink)}.btn.sec:hover{background:var(--sf2);border-color:#b8c2cf}
.btn.dng{background:var(--err);color:#fff}.btn.dng:hover{background:#991b1b}.btn.sm{height:32px;padding:0 12px;font-size:13px}.btn.ico{width:32px;padding:0}
.btn:disabled{opacity:.45;cursor:not-allowed}
.btn:focus-visible,summary:focus-visible,.tabs a:focus-visible{outline:none;box-shadow:0 0 0 3px rgba(35,39,46,.22)}
.msg{display:flex;align-items:flex-start;gap:10px;padding:13px 16px;border-radius:10px;margin-bottom:22px;font-weight:500;border:1px solid}.msg .i{margin-top:1px}
.msg.ok{background:#f0fdf4;border-color:#bbf7d0;color:#166534}.msg.err{background:#fef2f2;border-color:#fecaca;color:#991b1b}
.note{display:flex;gap:12px;padding:14px 16px;border-radius:10px;border:1px solid;font-size:13.5px;margin-bottom:22px}.note .i{margin-top:1px}.note b{display:block}
.note.info{background:#f5f7ff;border-color:#dfe5fb;color:#283c7d}.note.warn{background:#fffbeb;border-color:#fde68a;color:#92400e}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:24px}
.kpi{background:var(--sf);border:1px solid var(--bd);border-radius:var(--r);padding:18px 20px;box-shadow:var(--sh)}
.kpi-h{display:flex;align-items:center;justify-content:space-between;gap:10px;color:var(--mu);font-size:13px;font-weight:600}
.kpi-v{font-size:28px;font-weight:700;color:var(--ink);letter-spacing:-.02em;margin-top:8px;line-height:1.15}.kpi-v small{font-size:14px;color:var(--mu);font-weight:500;letter-spacing:0;margin-left:4px}
.kpi-f{margin-top:10px;font-size:12.5px;color:var(--mu)}.kpi .bar{margin-top:12px}
.ic{width:36px;height:36px;border-radius:10px;display:grid;place-items:center;flex:none}.ic .i{width:18px;height:18px}.ic.big{width:48px;height:48px;border-radius:14px}.ic.big .i{width:24px;height:24px}
.t-root{background:#e5e7eb;color:#23272e}.t-alpha{background:#f3e8ff;color:#7e22ce}.t-master{background:#e0e7ff;color:#4338ca}.t-whm{background:#ccfbf1;color:#0f766e}.t-plain{background:#f1f5f9;color:#475569}
.t-acct{background:#fef3c7;color:#b45309}.t-disk{background:#e0f2fe;color:#0369a1}.t-bw{background:#fce7f3;color:#be185d}.t-err{background:var(--errs);color:var(--err)}.t-warn{background:#fef3c7;color:#b45309}.t-ok{background:var(--oks);color:var(--ok)}
.bar{height:6px;background:var(--ln);border-radius:99px;overflow:hidden}.bar i{display:block;height:100%;border-radius:inherit;background:var(--navy2)}.bar i.w{background:#d97706}.bar i.h{background:var(--err)}
.bar.off{background:repeating-linear-gradient(90deg,#e2e8f0 0 5px,transparent 5px 9px)}
.card{background:var(--sf);border:1px solid var(--bd);border-radius:var(--r);box-shadow:var(--sh)}
.card+.card{margin-top:20px}.stack>.card+.card{margin-top:0}
.card-h{display:flex;align-items:center;justify-content:space-between;gap:12px 16px;flex-wrap:wrap;padding:16px 20px;border-bottom:1px solid var(--bd)}
.card-h h2{margin:0;font-size:15px;color:var(--ink);font-weight:700;letter-spacing:-.01em}.card-h p{margin:2px 0 0;color:var(--mu);font-size:13px}
.card-b{padding:20px}.tools{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.search{position:relative}.search .i{position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--fa);width:16px;height:16px}.search input[type=search]{padding-left:34px;width:250px;height:36px}
.tbl{width:100%;border-collapse:separate;border-spacing:0}
.tbl th{text-align:left;font-size:11.5px;font-weight:700;color:var(--mu);text-transform:uppercase;letter-spacing:.05em;padding:10px 16px;background:var(--sf2);border-bottom:1px solid var(--bd);white-space:nowrap}
.tbl td{padding:13px 16px;border-bottom:1px solid var(--ln);vertical-align:middle}.tbl tbody tr:last-child td{border-bottom:0}.tbl tbody tr:hover td{background:#fafbfd}
.tbl th:first-child,.tbl td:first-child{padding-left:20px}.tbl th:last-child,.tbl td:last-child{padding-right:20px}.tbl .r{text-align:right}
.ident{display:flex;align-items:center;gap:12px;min-width:0}.ident b{display:block;color:var(--ink);font-weight:600}
.ident small{display:block;color:var(--mu);font-size:12.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:240px}
.av{width:36px;height:36px;border-radius:50%;display:grid;place-items:center;font-weight:700;font-size:12.5px;flex:none;text-transform:uppercase;letter-spacing:.02em}
.pill{display:inline-flex;align-items:center;gap:6px;border-radius:99px;padding:2px 10px;font-size:12px;font-weight:600;white-space:nowrap;line-height:20px}
.dot{width:6px;height:6px;border-radius:50%;background:currentColor}.st-ok{background:var(--oks);color:var(--ok)}.st-off{background:var(--errs);color:var(--err)}
.m{min-width:104px}.m .mt{display:flex;justify-content:space-between;align-items:baseline;gap:8px;font-size:13px}.m .mt b{color:var(--ink);font-weight:600}.m .mt span{color:var(--mu);font-size:12px}.m .bar{margin-top:6px;height:5px}
.kv{display:flex;justify-content:space-between;gap:12px;font-size:13px;white-space:nowrap}.kv span{color:var(--mu)}.kv b{color:var(--ink);font-weight:600}.kv+.kv{margin-top:2px}
.acts{display:flex;gap:6px;justify-content:flex-end;align-items:center}
details.menu{position:relative;display:inline-block}details.menu>summary{list-style:none}details.menu>summary::-webkit-details-marker{display:none}
details.menu[open]>summary.btn.sec{background:var(--sf2)}
.pop{position:absolute;right:0;top:calc(100% + 6px);min-width:230px;background:var(--sf);border:1px solid var(--bd);border-radius:12px;box-shadow:0 14px 36px rgba(15,23,42,.16),0 2px 6px rgba(15,23,42,.06);padding:6px;z-index:30;text-align:left}
.pop a{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:7px;color:var(--tx);text-decoration:none;font-size:13.5px;font-weight:500;white-space:nowrap}
.pop a:hover{background:var(--sf2);color:var(--ink)}.pop a .i{width:16px;height:16px;color:var(--mu)}
.pop a.dng,.pop a.dng .i{color:var(--err)}.pop a.dng:hover{background:#fef2f2}.pop hr{border:0;border-top:1px solid var(--bd);margin:6px 0}
.pop .lbl{padding:6px 10px 4px;font-size:11px;text-transform:uppercase;letter-spacing:.06em;color:var(--fa);font-weight:700}
.pop.wide{min-width:320px}.pop.wide a{align-items:flex-start;white-space:normal;padding:10px}.pop.wide a b{display:block;color:var(--ink);font-weight:600}.pop.wide a small{display:block;color:var(--mu);font-weight:400;font-size:12.5px}
.pop.wide .ic{width:32px;height:32px;border-radius:9px}.pop.wide .ic .i{color:inherit}
.empty{text-align:center;padding:52px 24px;color:var(--mu)}.empty .ic{margin:0 auto 14px}.empty h3{margin:0 0 4px;color:var(--ink);font-size:15px}.empty p{margin:0 auto;max-width:440px}.empty .tools{justify-content:center;margin-top:18px}
.tree,.tree ul{list-style:none;margin:0;padding:0}.tree ul{margin-left:17px;padding-left:24px}
.tree li{position:relative;padding:5px 0}.tree ul>li:before{content:"";position:absolute;left:-24px;top:23px;width:18px;border-top:1px dashed var(--bd2)}.tree ul>li:after{content:"";position:absolute;left:-24px;top:0;bottom:0;border-left:1px dashed var(--bd2)}.tree ul>li:last-child:after{bottom:auto;height:23px}
.node{display:inline-flex;align-items:center;gap:10px;padding:5px 14px 5px 5px;border:1px solid var(--bd);border-radius:99px;background:var(--sf);text-decoration:none;max-width:100%}
a.node:hover{border-color:var(--bd2);box-shadow:var(--sh)}.node .av{width:28px;height:28px;font-size:11px}.node b{color:var(--ink);font-weight:600;font-size:13.5px}.node small{color:var(--mu);font-size:12px;white-space:nowrap}
.split{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:24px;align-items:start}.stack{display:grid;gap:20px;align-content:start}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 20px}
.field label{display:block;font-weight:600;color:var(--ink);font-size:13.5px;margin-bottom:6px}.field .opt-t{color:var(--fa);font-weight:500}
.hint{margin:6px 0 0;color:var(--mu);font-size:12.5px}
input[type=text],input[type=number],input[type=search],input[type=password],select{width:100%;height:40px;padding:0 12px;border:1px solid var(--bd2);border-radius:8px;background:var(--sf);font:inherit;color:var(--ink);transition:border-color .15s,box-shadow .15s}
input::placeholder{color:var(--fa)}input:hover,select:hover{border-color:#b8c2cf}
input:focus,select:focus{outline:none;border-color:var(--navy2);box-shadow:0 0 0 3px rgba(35,39,46,.12)}
select{-webkit-appearance:none;appearance:none;padding-right:36px;background:var(--sf) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E") no-repeat right 12px center/16px}
.inp{position:relative}.inp .suf{position:absolute;right:12px;top:50%;transform:translateY(-50%);color:var(--fa);font-size:12px;font-weight:700;pointer-events:none}.inp input{padding-right:46px}
.switch{display:flex;gap:14px;align-items:flex-start;cursor:pointer;padding:14px 0;position:relative}.switch+.switch{border-top:1px solid var(--ln)}
.switch input{position:absolute;opacity:0;width:1px;height:1px}
.sw{flex:none;width:40px;height:22px;border-radius:99px;background:#cbd5e1;position:relative;transition:background .15s;margin-top:1px}
.sw:after{content:"";position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:#fff;box-shadow:0 1px 2px rgba(0,0,0,.25);transition:transform .15s}
.switch input:checked+.sw{background:var(--navy)}.switch input:checked+.sw:after{transform:translateX(18px)}.switch input:focus-visible+.sw{box-shadow:0 0 0 3px rgba(35,39,46,.22)}
.sw-t b{display:block;color:var(--ink);font-weight:600;font-size:13.5px}.sw-t small{display:block;color:var(--mu);font-size:12.5px}
.divider{border:0;border-top:1px solid var(--ln);margin:20px 0 6px}
.formfoot{display:flex;justify-content:flex-end;gap:10px;margin-top:20px;padding:16px 20px;background:var(--sf);border:1px solid var(--bd);border-radius:var(--r);box-shadow:var(--sh)}
.about{display:flex;gap:14px;align-items:flex-start}.about h3{margin:0;font-size:14px;color:var(--ink)}.about p{margin:2px 0 0;color:var(--mu);font-size:13px}
.ticks{list-style:none;margin:16px 0 0;padding:0;display:grid;gap:8px;font-size:13px}.ticks li{display:flex;gap:8px;align-items:center}.ticks .i{width:16px;height:16px;color:var(--ok)}
.dl{display:grid;gap:14px;margin:0}.dl dt{color:var(--mu);font-size:12.5px;font-weight:600;margin-bottom:4px}.dl dd{margin:0}
.dl .m{min-width:0}.links a{display:flex;align-items:center;gap:10px;padding:9px 0;color:var(--tx);text-decoration:none;font-weight:500;border-bottom:1px solid var(--ln)}
.links a:last-child{border-bottom:0}.links a:hover{color:var(--ink)}.links a .i{width:16px;height:16px;color:var(--mu)}.links a.dng,.links a.dng .i{color:var(--err)}
.profile{display:flex;align-items:center;gap:14px}.profile .av{width:48px;height:48px;font-size:16px}.profile b{display:block;color:var(--ink);font-size:16px}.profile .meta{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:4px;color:var(--mu);font-size:13px}
.confirm{max-width:680px}.confirm .card-b{padding:28px}
.cf-h{display:flex;gap:16px;align-items:flex-start;margin-bottom:22px}.cf-h h2{margin:2px 0 4px;font-size:17px;color:var(--ink);letter-spacing:-.01em}.cf-h p{margin:0;color:var(--mu)}
.impact{list-style:none;margin:0 0 20px;padding:0;border:1px solid var(--bd);border-radius:10px}
.impact li{display:flex;gap:12px;padding:12px 14px;border-bottom:1px solid var(--ln)}.impact li:last-child{border:0}.impact li>.i{color:var(--mu);margin-top:2px;width:16px;height:16px}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}.chip{display:inline-flex;padding:2px 9px;border-radius:6px;background:#f1f5f9;border:1px solid var(--bd);font-size:12.5px;font-weight:600;color:var(--tx)}
.check{display:flex;gap:10px;align-items:center;padding:12px 14px;border-radius:9px;background:var(--sf2);border:1px solid var(--bd);cursor:pointer;font-weight:500;margin-bottom:20px}
.check input,.opt input{width:16px;height:16px;accent-color:var(--navy);flex:none}
.flow{display:flex;align-items:center;justify-content:center;gap:16px;padding:20px;background:var(--sf2);border:1px solid var(--bd);border-radius:10px;margin-bottom:20px}.flow>.i{color:var(--fa)}
.flow .pill{font-size:13px;padding:5px 14px}
.cf-foot{display:flex;justify-content:flex-end;gap:10px;padding-top:20px;border-top:1px solid var(--ln)}
.opts{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px}
.opt{display:flex;gap:12px;align-items:flex-start;padding:12px 14px;border:1px solid var(--bd);border-radius:10px;cursor:pointer;transition:border-color .15s,background .15s}
.opt:hover{border-color:var(--bd2)}.opt input{margin-top:2px}.opt.sel{border-color:var(--navy2);background:var(--sf2);box-shadow:inset 0 0 0 1px var(--navy2)}
.opt b{display:block;color:var(--ink);font-weight:600}.opt small{color:var(--mu);font-size:12.5px}
.det{max-width:420px;color:var(--mu);font-size:13px}
.solo{max-width:460px;margin:12vh auto;padding:0 20px;text-align:center}.solo .card-b{padding:36px 32px}.solo .ic{margin:0 auto 16px}.solo h1{font-size:20px}.solo p{color:var(--mu);margin:8px 0 0}.solo-f{color:var(--fa);font-size:12px;margin-top:16px}
.charts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px}.chart{border:1px solid var(--ln);border-radius:10px;padding:14px 14px 6px}
.ch-h{display:flex;justify-content:space-between;align-items:baseline;gap:10px;font-size:13px;font-weight:600;color:var(--mu);margin-bottom:6px}.ch-h b{color:var(--ink);font-size:16px}
.chart svg{display:block;width:100%;height:auto}.chart text{font-size:11px;fill:#94a3b8;font-family:inherit}.chart .gl{stroke:#eef2f6;stroke-width:1}
.ch-empty{padding:40px 10px;text-align:center;color:var(--fa);font-size:13px}.acts form{display:inline-flex;margin:0}
@media (max-width:900px){.charts{grid-template-columns:1fr}}
.foot a{color:var(--mu);text-decoration:none}.foot a:hover{color:var(--ink);text-decoration:underline}
.busy:before{content:"";position:fixed;top:0;left:0;height:3px;width:100%;z-index:99;background:linear-gradient(90deg,transparent,var(--brand),transparent);background-size:40% 100%;background-repeat:no-repeat;animation:ghr-load 1s linear infinite}
.busy main{opacity:.55;transition:opacity .2s .15s;pointer-events:none}.busy .btn.go{pointer-events:none}
@keyframes ghr-load{from{background-position:-40% 0}to{background-position:140% 0}}
.foot{max-width:1320px;margin:0 auto;padding:28px 28px 32px;color:var(--fa);font-size:12px;display:flex;justify-content:space-between;gap:12px}
@media (max-width:1100px){.split{grid-template-columns:1fr}.hide-md{display:none}}
@media (max-width:760px){.top,.tabs{padding-left:16px;padding-right:16px}main{padding:22px 16px 8px}.who>span{display:none}.grid2{grid-template-columns:1fr}.search,.search input[type=search]{width:100%}.tw{overflow-x:auto}.hide-sm{display:none}}
CSS;
    }

    private static function js(): string
    {
        return <<<'JS'
(function(){var d=document;function all(s,r){return Array.prototype.slice.call((r||d).querySelectorAll(s));}
var busy=false;function go(){busy=true;d.body.classList.add('busy');setTimeout(function(){busy=false;d.body.classList.remove('busy');},20000);}
window.addEventListener('pageshow',function(){busy=false;d.body.classList.remove('busy');});
d.addEventListener('submit',function(e){var m=e.target.getAttribute('data-confirm');if(busy||(m&&!window.confirm(m))){e.preventDefault();return;}go();var b=e.target.querySelector('button[type=submit]');if(b){b.classList.add('go');}});
d.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a[href]');if(!a||e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||a.target){return;}var h=a.getAttribute('href');if(!h||h.charAt(0)==='#'){return;}if(busy){e.preventDefault();return;}go();},true);
d.addEventListener('click',function(e){all('details.menu[open]').forEach(function(m){if(!m.contains(e.target)){m.removeAttribute('open');}});});
d.addEventListener('keydown',function(e){if(e.key==='Escape'){all('details.menu[open]').forEach(function(m){m.removeAttribute('open');});}});
all('[data-table]').forEach(function(box){var id=box.getAttribute('data-table'),t=d.getElementById(id);if(!t){return;}
var q=box.querySelector('input[type=search]'),tier='all',btns=all('[data-tier]',box),none=d.getElementById(id+'-none');
function run(){var s=((q&&q.value)||'').toLowerCase().trim(),n=0;all('tbody tr',t).forEach(function(r){var ok=(tier==='all'||r.getAttribute('data-tier')===tier)&&(!s||r.textContent.toLowerCase().indexOf(s)>-1);r.hidden=!ok;if(ok){n++;}});if(none){none.hidden=n>0;}}
btns.forEach(function(b){b.addEventListener('click',function(){tier=b.getAttribute('data-tier');btns.forEach(function(x){x.classList.toggle('on',x===b);x.setAttribute('aria-pressed',x===b?'true':'false');});run();});});
if(q){q.addEventListener('input',run);}});
all('[data-needs]').forEach(function(b){var c=d.getElementById(b.getAttribute('data-needs'));if(!c){return;}function u(){b.disabled=!c.checked;}c.addEventListener('change',u);u();});
all('[data-refresh]').forEach(function(el){setTimeout(function(){if(!busy){location.href=el.getAttribute('data-refresh');}},10000);});
all('#move-res').forEach(function(f){var u=f.querySelector('[name=user]'),p=f.querySelector('[name=parent]');function sync(){var t=u.options[u.selectedIndex].getAttribute('data-tier'),first=null;all('option',p).forEach(function(o){var ok=(' '+o.getAttribute('data-for')+' ').indexOf(' '+t+' ')>-1&&o.value!==u.value;o.disabled=!ok;o.hidden=!ok;if(ok&&!first){first=o;}});if(p.selectedOptions[0]&&p.selectedOptions[0].disabled&&first){p.value=first.value;}}u.addEventListener('change',sync);sync();});
all('.opt input').forEach(function(i){function u(){i.closest('.opt').classList.toggle('sel',i.checked);}i.addEventListener('change',u);u();});
})();
JS;
    }

    // ----------------------------------------------------------- small parts

    private static function icon(string $name): string
    {
        return '<svg class="i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . (self::ICONS[$name] ?? '') . '</svg>';
    }

    private static function avatar(string $user, string $cls): string
    {
        return '<span class="av ' . $cls . '" aria-hidden="true">' . self::h(substr($user, 0, 2)) . '</span>';
    }

    private static function tierPill(string $tier): string
    {
        $name = $tier === 'plain' ? 'Unmanaged' : (Hierarchy::TIER_NAMES[$tier] ?? $tier);
        return '<span class="pill t-' . $tier . '">' . self::h($name) . '</span>';
    }

    private static function statusPill(bool $suspended): string
    {
        return $suspended ? '<span class="pill st-off"><i class="dot"></i>Suspended</span>' : '<span class="pill st-ok"><i class="dot"></i>Active</span>';
    }

    private static function mb(float $mb): string
    {
        if ($mb >= 1048576) {
            return number_format($mb / 1048576, 2) . ' TB';
        }
        return $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb, 0) . ' MB';
    }

    private static function num(float $v, bool $isMb): string
    {
        return $isMb ? self::mb($v) : number_format($v);
    }

    private static function pct(float $used, $limit): int
    {
        $l = (float)$limit;
        return $l > 0 ? (int)min(100, round($used / $l * 100)) : ($used > 0 ? 100 : 0);
    }

    private static function bar(?int $pct): string
    {
        if ($pct === null) {
            return '<div class="bar off"></div>';
        }
        return '<div class="bar"><i class="' . ($pct >= 90 ? 'h' : ($pct >= 75 ? 'w' : '')) . '" style="width:' . $pct . '%"></i></div>';
    }

    /** Used against limit, with a meter. A null limit means unlimited. */
    private static function meter(float $used, $limit, bool $isMb = false): string
    {
        $u = self::num($used, $isMb);
        if ($limit === null) {
            return '<div class="m"><div class="mt"><b>' . self::h($u) . '</b><span>Unlimited</span></div>' . self::bar(null) . '</div>';
        }
        return '<div class="m"><div class="mt"><b>' . self::h($u) . '</b><span>of ' . self::h(self::num((float)$limit, $isMb)) . '</span></div>' . self::bar(self::pct($used, $limit)) . '</div>';
    }

    private static function kpi(string $label, string $icon, string $cls, string $value, string $foot): string
    {
        return '<div class="kpi"><div class="kpi-h">' . self::h($label) . '<span class="ic ' . $cls . '">' . self::icon($icon) . '</span></div>'
            . '<div class="kpi-v">' . $value . '</div><div class="kpi-f">' . $foot . '</div></div>';
    }

    private static function usageKpi(string $label, string $icon, string $cls, float $used, $limit, bool $isMb = false): string
    {
        $u = self::h(self::num($used, $isMb));
        if ($limit === null) {
            return '<div class="kpi"><div class="kpi-h">' . self::h($label) . '<span class="ic ' . $cls . '">' . self::icon($icon) . '</span></div>'
                . '<div class="kpi-v">' . $u . '</div>' . self::bar(null) . '<div class="kpi-f">No limit set</div></div>';
        }
        $pct  = self::pct($used, $limit);
        $left = max(0.0, (float)$limit - $used);
        return '<div class="kpi"><div class="kpi-h">' . self::h($label) . '<span class="ic ' . $cls . '">' . self::icon($icon) . '</span></div>'
            . '<div class="kpi-v">' . $u . '<small>/ ' . self::h(self::num((float)$limit, $isMb)) . '</small></div>' . self::bar($pct)
            . '<div class="kpi-f">' . $pct . '% used · ' . self::h(self::num($left, $isMb)) . ' left</div></div>';
    }

    /** @return array<string,float|int> */
    private static function usage(Context $c, string $u): array
    {
        if (!isset(self::$usageMemo[$u])) {
            self::$usageMemo[$u] = $c->hz->usage($u);
        }
        return self::$usageMemo[$u];
    }

    private static function hidden(Context $c, string $action): string
    {
        return '<input type="hidden" name="csrf" value="' . self::h($c->csrf) . '"><input type="hidden" name="action" value="' . self::h($action) . '">';
    }

    /** Current value of a field: what was just submitted, else $default. */
    private static function val(Context $c, string $key, string $default): string
    {
        return $c->refill ? $c->req->post($key, $default) : $default;
    }

    private static function section(string $title, string $desc, string $inner): string
    {
        return '<section class="card"><div class="card-h"><div><h2>' . self::h($title) . '</h2>' . ($desc !== '' ? '<p>' . self::h($desc) . '</p>' : '') . '</div></div>'
            . '<div class="card-b">' . $inner . '</div></section>';
    }

    private static function field(string $id, string $label, string $control, string $hint = ''): string
    {
        return '<div class="field"><label for="' . $id . '">' . self::h($label) . '</label>' . $control . ($hint !== '' ? '<p class="hint">' . self::h($hint) . '</p>' : '') . '</div>';
    }

    private static function toggle(string $name, string $title, string $desc, bool $on): string
    {
        return '<label class="switch"><input type="checkbox" id="' . $name . '" name="' . $name . '" value="1"' . ($on ? ' checked' : '') . '><span class="sw"></span>'
            . '<span class="sw-t"><b>' . self::h($title) . '</b><small>' . self::h($desc) . '</small></span></label>';
    }

    private static function emptyState(string $icon, string $title, string $text, string $extra = ''): string
    {
        return '<div class="empty"><div class="ic big t-plain">' . self::icon($icon) . '</div><h3>' . self::h($title) . '</h3><p>' . self::h($text) . '</p>' . $extra . '</div>';
    }

    /** The reseller types the logged-in user can see lists of. */
    private static function visibleTiers(Context $c): array
    {
        if ($c->isRoot) {
            return ['alpha', 'master', 'whm'];
        }
        return $c->tier === 'alpha' ? ['master', 'whm'] : ['whm'];
    }

    private static function tierIcon(string $t): string
    {
        return $t === 'alpha' ? 'layers' : ($t === 'master' ? 'stack' : 'server');
    }

    private static function listUrl(string $tier): string
    {
        return in_array($tier, Validate::TIERS, true) ? 'app.cgi?view=list&amp;tier=' . $tier : 'app.cgi';
    }

    /** "+ WHM", "+ Master", "+ Alpha" buttons for what the user may create. */
    private static function addButtons(Context $c, string $only = ''): string
    {
        $out = '';
        foreach (array_reverse(Service::CREATABLE[$c->tier] ?? []) as $t) {
            if ($only !== '' && $t !== $only) {
                continue;
            }
            $out .= '<a class="btn ' . ($only !== '' ? 'pri' : 'sec') . '" href="app.cgi?view=create&amp;tier=' . $t . '">' . self::icon('plus') . ($only !== '' ? 'Add ' . Hierarchy::TIER_NAMES[$t] . ' reseller' : Hierarchy::TIER_NAMES[$t]) . '</a>';
        }
        return $out === '' ? '' : '<div class="tools">' . $out . '</div>';
    }

    // ------------------------------------------------------------- dashboard

    private static function dashboard(Context $c): string
    {
        $hz    = $c->hz;
        $snap  = $hz->snapshot();
        $body  = '';
        $from  = $c->isRoot ? 'root' : $c->user;
        $scope = $hz->subtree($from);

        $count = ['alpha' => 0, 'master' => 0, 'whm' => 0];
        foreach ($scope as $r) {
            $t = (string)$hz->tier($r);
            if (isset($count[$t])) {
                $count[$t]++;
            }
        }

        if ($c->isRoot) {
            $susp = 0;
            foreach ($snap->accounts as $a) {
                $susp += !empty($a['suspended']) ? 1 : 0;
            }
            $link = function (string $t): string {
                return '<a href="' . self::listUrl($t) . '" style="text-decoration:none">View list →</a>';
            };
            $body .= '<div class="kpis">'
                . self::kpi('Alpha resellers', 'layers', 't-alpha', (string)$count['alpha'], $link('alpha'))
                . self::kpi('Master resellers', 'stack', 't-master', (string)$count['master'], $link('master'))
                . self::kpi('WHM resellers', 'server', 't-whm', (string)$count['whm'], $link('whm'))
                . self::kpi('cPanel accounts', 'users', 't-acct', number_format(count($snap->accounts)), $susp . ' suspended')
                . '</div>';
        } else {
            $l = (array)($hz->record($c->user)['limits'] ?? []);
            $u = self::usage($c, $c->user);
            $body .= '<div class="kpis">';
            if ($c->tier === 'alpha') {
                $body .= self::usageKpi('Master resellers', 'stack', 't-master', $u['masters'], $l['master_limit'] ?? null);
            }
            $body .= self::usageKpi('WHM resellers', 'server', 't-whm', $u['whms'], $l['whm_limit'] ?? null)
                . self::usageKpi('cPanel accounts', 'users', 't-acct', $u['cpanel'], $l['cpanel_limit'] ?? null)
                . self::usageKpi('Disk space', 'disk', 't-disk', $u['disk_mb'], $l['disk_mb'] ?? null, true)
                . self::usageKpi('Bandwidth this month', 'transfer', 't-bw', $u['bw_mb'], $l['bw_mb'] ?? null, true)
                . '</div>';
        }

        $body .= $c->isRoot ? self::serverCharts($c) : self::branchCharts($c, $c->user);
        $body .= '<section class="card"><div class="card-h"><div><h2>Hierarchy</h2><p>Who sits under whom. Limits apply to each reseller’s whole branch.</p></div></div>';
        $body .= $scope
            ? '<div class="card-b"><ul class="tree"><li>' . self::treeNode($c, $from, true) . self::treeChildren($c, $from) . '</li></ul></div></section>'
            : self::emptyState('users', 'No resellers yet', 'Turn an existing cPanel account into a reseller to get started. Its website, email and files stay as they are.', self::addButtons($c)) . '</section>';

        $sub = $c->isRoot ? 'All resellers on this server at a glance.' : 'Your allowance and the resellers in your branch.';
        return self::layout($c, 'Dashboard', $body, ['sub' => self::h($sub), 'actions' => self::addButtons($c)]);
    }

    /** One reseller type: Alpha, Master or WHM resellers. */
    private static function listPage(Context $c, string $tier): string
    {
        if (!in_array($tier, self::visibleTiers($c), true)) {
            return self::dashboard($c);
        }
        $hz    = $c->hz;
        $snap  = $hz->snapshot();
        $name  = Hierarchy::TIER_NAMES[$tier];
        $users = [];
        foreach ($hz->subtree($c->isRoot ? 'root' : $c->user) as $r) {
            if ($hz->tier($r) === $tier) {
                $users[] = $r;
            }
        }
        $opts = ['tab' => 'list-' . $tier, 'sub' => self::h(self::TIER_ABOUT[$tier][0]), 'actions' => self::addButtons($c, $tier)];
        $title = $name . ' Resellers';
        if (!$users) {
            return self::layout($c, $title, '<section class="card">' . self::emptyState(self::tierIcon($tier), 'No ' . $name . ' resellers yet',
                'Turn an existing cPanel account into a ' . $name . ' reseller. Its website, email and files stay as they are.', self::addButtons($c, $tier)) . '</section>', $opts);
        }

        $rows = '';
        foreach ($users as $r) {
            $rec  = $hz->record($r);
            $l    = (array)($rec['limits'] ?? []);
            $u    = self::usage($c, $r);
            $acct = $snap->accounts[$r] ?? ['domain' => '', 'owner' => '?', 'plan' => '', 'suspended' => false];
            $susp = !empty($acct['suspended']) || !empty($rec['suspended']);
            $auto = !empty($rec['auto']);
            $rows .= '<tr><td><div class="ident">' . self::avatar($r, 't-' . $tier) . '<span><b>' . self::h($r) . '</b><small>' . self::h((string)$acct['domain']) . '</small></span></div></td>'
                . ($tier !== 'alpha' ? '<td class="hide-sm">' . self::h($hz->parent($r)) . '</td>' : '');
            if ($tier === 'alpha') {
                $rows .= '<td>' . self::meter($u['masters'], $l['master_limit'] ?? null) . '</td>';
            }
            if ($tier !== 'whm') {
                $rows .= '<td>' . self::meter($u['whms'], $l['whm_limit'] ?? null) . '</td>';
            }
            $rows .= '<td>' . ($auto ? '<b style="color:var(--ink)">' . number_format($u['cpanel']) . '</b> <span class="mu">· WHM limits</span>' : self::meter($u['cpanel'], $l['cpanel_limit'] ?? null)) . '</td>'
                . '<td class="hide-sm">' . ($auto ? '<b style="color:var(--ink)">' . self::h(self::mb($u['disk_mb'])) . '</b>' : self::meter($u['disk_mb'], $l['disk_mb'] ?? null, true)) . '</td>'
                . '<td class="hide-md">' . ($auto ? '<b style="color:var(--ink)">' . self::h(self::mb($u['bw_mb'])) . '</b>' : self::meter($u['bw_mb'], $l['bw_mb'] ?? null, true)) . '</td>'
                . '<td class="hide-md">' . self::h((string)$acct['plan']) . '</td>'
                . '<td>' . self::statusPill($susp) . '</td>'
                . '<td><div class="acts">' . self::rowActions($c, $r, $tier, $susp) . '</div></td></tr>';
        }
        $th = '<tr><th>Reseller</th>' . ($tier !== 'alpha' ? '<th class="hide-sm">Under</th>' : '') . ($tier === 'alpha' ? '<th>Masters</th>' : '') . ($tier !== 'whm' ? '<th>WHMs</th>' : '')
            . '<th>Accounts</th><th class="hide-sm">Disk</th><th class="hide-md">Bandwidth</th><th class="hide-md">Package</th><th>Status</th><th class="r"><span hidden>Actions</span></th></tr>';
        $id   = 'list-' . $tier;
        $body = '<section class="card" data-table="' . $id . '"><div class="card-h"><div><h2>' . $name . ' resellers</h2><p>' . count($users) . ' in total</p></div>'
            . '<div class="tools"><label class="search">' . self::icon('search') . '<input type="search" placeholder="Search username or domain" aria-label="Search ' . $name . ' resellers"></label></div></div>'
            . '<div class="tw"><table class="tbl" id="' . $id . '"><thead>' . $th . '</thead><tbody>' . $rows . '</tbody></table></div>'
            . '<div id="' . $id . '-none" hidden>' . self::emptyState('search', 'No matches', 'No reseller matches this search.') . '</div></section>';
        return self::layout($c, $title, $body, $opts);
    }

    private static function limitText(float $used, $limit): string
    {
        return number_format($used) . ' / ' . ($limit === null ? '∞' : number_format((int)$limit));
    }

    private static function rowActions(Context $c, string $r, string $tier, bool $suspended): string
    {
        if (!$c->hz->canManage($c->user, $c->isRoot, $r)) {
            return '';
        }
        $q    = '&amp;user=' . rawurlencode($r);
        $menu = '<a href="app.cgi?view=accounts' . $q . '">' . self::icon('list') . 'View accounts</a>';
        $tierLinks = '';
        foreach (['alpha', 'master', 'whm'] as $to) {
            if (Service::canChangeTier($c->tier, $tier, $to)) {
                $upgrade = array_search($to, Validate::TIERS, true) < array_search($tier, Validate::TIERS, true);
                $tierLinks .= '<a href="app.cgi?view=tier' . $q . '&amp;to=' . $to . '">' . self::icon($upgrade ? 'up' : 'down') . ($upgrade ? 'Upgrade' : 'Downgrade') . ' to ' . Hierarchy::TIER_NAMES[$to] . '</a>';
            }
        }
        if ($tierLinks !== '') {
            $menu .= '<hr><div class="lbl">Change type</div>' . $tierLinks;
        }
        $menu .= '<hr>' . ($suspended
            ? '<a href="app.cgi?view=unsuspend' . $q . '">' . self::icon('play') . 'Unsuspend</a>'
            : '<a href="app.cgi?view=suspend' . $q . '">' . self::icon('pause') . 'Suspend</a>')
            . '<a class="dng" href="app.cgi?view=remove' . $q . '">' . self::icon('userx') . 'Remove reseller rights</a>';
        return '<a class="btn sec sm" href="app.cgi?view=edit' . $q . '">' . self::icon('edit') . 'Manage</a>'
            . '<details class="menu"><summary class="btn sec sm ico" aria-label="More actions for ' . self::h($r) . '">' . self::icon('dots') . '</summary><div class="pop">' . $menu . '</div></details>';
    }

    private static function treeNode(Context $c, string $u, bool $top = false): string
    {
        $hz = $c->hz;
        if ($u === 'root') {
            return '<span class="node">' . self::avatar('root', 't-root') . '<b>root</b><small>Server</small></span>';
        }
        $tier = (string)$hz->tier($u);
        $n    = (int)self::usage($c, $u)['cpanel'];
        $susp = !empty($hz->record($u)['suspended']);
        $in   = self::avatar($u, 't-' . $tier) . '<b>' . self::h($u) . '</b><small>' . Hierarchy::TIER_NAMES[$tier] . ' · ' . $n . ' account' . ($n === 1 ? '' : 's') . ($susp ? ' · suspended' : '') . '</small>';
        return (!$top && $hz->canManage($c->user, $c->isRoot, $u))
            ? '<a class="node" href="app.cgi?view=edit&amp;user=' . rawurlencode($u) . '">' . $in . '</a>'
            : '<span class="node">' . $in . '</span>';
    }

    private static function treeChildren(Context $c, string $u, int $depth = 0): string
    {
        $kids = $c->hz->children($u);
        if (!$kids || $depth > 8) {
            return '';
        }
        $out = '<ul>';
        foreach ($kids as $k) {
            $out .= '<li>' . self::treeNode($c, $k) . self::treeChildren($c, $k, $depth + 1) . '</li>';
        }
        return $out . '</ul>';
    }

    // ----------------------------------------------------------------- forms

    private static function create(Context $c): string
    {
        $tier = $c->req->get('tier', 'whm');
        if (!in_array($tier, Service::CREATABLE[$c->tier] ?? [], true)) {
            $tier = (Service::CREATABLE[$c->tier] ?? ['whm'])[0];
        }
        $hz      = $c->hz;
        $snap    = $hz->snapshot();
        $state   = $snap->state;
        $name    = Hierarchy::TIER_NAMES[$tier];
        $title   = 'New ' . $name . ' reseller';
        $parents = $hz->parentChoices($c->user, $c->isRoot, $tier);
        if (!$parents) {
            return self::layout($c, $title, '<section class="card">' . self::emptyState('alert', 'Nowhere to place it yet',
                'A ' . $name . ' reseller needs a reseller of a higher type above it. Create that first.') . '</section>', ['back' => self::listUrl($tier), 'tab' => 'list-' . $tier]);
        }
        $user = self::val($c, 'user', $c->req->get('user'));
        $list = '';
        foreach ($hz->promotableAccounts($c->user, $c->isRoot) as $a) {
            $list .= '<option value="' . self::h($a) . '">' . self::h($a . ' — ' . ($snap->accounts[$a]['domain'] ?? '')) . '</option>';
        }

        $form = '<div class="stack">'
            . self::section('Account', 'The existing cPanel account that becomes the reseller.',
                self::field('user', 'cPanel username', '<input type="text" id="user" name="user" list="accts" required autocomplete="off" spellcheck="false" placeholder="Start typing a username" value="' . self::h($user) . '"><datalist id="accts">' . $list . '</datalist>',
                    'The account keeps its website, email and files.'))
            . self::section('Placement and ownership', 'Where the reseller sits in the hierarchy.',
                '<div class="grid2">' . self::parentRow($c, $parents, self::val($c, 'parent', $c->isRoot ? $parents[0] : $c->user))
                . self::ownerRow($c, self::val($c, 'owner', (string)$state['settings']['default_owner'])) . '</div>')
            . self::section('Privileges', 'What the reseller may do inside WHM.', self::aclRow($c, self::val($c, 'acl', (string)$state['settings']['default_acl']), true))
            . self::section('Limits', 'Leave a limit empty for unlimited. Limits cover the reseller’s whole branch.', self::limitRows($c, $tier, []))
            . '</div>';

        $body = '<form method="post" action="app.cgi?view=create&amp;tier=' . $tier . '">' . self::hidden($c, 'create') . '<input type="hidden" name="tier" value="' . $tier . '">'
            . '<div class="split"><div>' . $form
            . '<div class="formfoot"><a class="btn sec" href="' . self::listUrl($tier) . '">Cancel</a><button class="btn pri" type="submit">' . self::icon('userplus') . 'Create ' . $name . ' reseller</button></div></div>'
            . '<aside class="stack">' . self::aboutCard($tier) . self::capacityCard($c) . '</aside></div></form>';
        return self::layout($c, $title, $body, ['back' => self::listUrl($tier), 'tab' => 'list-' . $tier, 'sub' => self::h(self::TIER_ABOUT[$tier][0])]);
    }

    private static function aboutCard(string $tier): string
    {
        $ticks = '';
        foreach (self::TIER_ABOUT[$tier][1] as $t) {
            $ticks .= '<li>' . self::icon('ok') . 'Can create ' . self::h($t) . '</li>';
        }
        return '<section class="card"><div class="card-b"><div class="about"><span class="ic t-' . $tier . '">' . self::icon($tier === 'alpha' ? 'layers' : ($tier === 'master' ? 'stack' : 'server')) . '</span>'
            . '<div><h3>' . Hierarchy::TIER_NAMES[$tier] . ' reseller</h3><p>' . self::h(self::TIER_ABOUT[$tier][0]) . '</p></div></div><ul class="ticks">' . $ticks . '</ul></div></section>';
    }

    /** What the logged-in reseller still has free to hand out. */
    private static function capacityCard(Context $c): string
    {
        if ($c->isRoot) {
            return '<div class="note info" style="margin:0">' . self::icon('shield') . '<div><b>Checked at every level</b>Each limit is checked against every reseller above, and WHM enforces account, disk and bandwidth limits.</div></div>';
        }
        $l   = (array)($c->hz->record($c->user)['limits'] ?? []);
        $u   = self::usage($c, $c->user);
        $map = ['master_limit' => ['Master resellers', 'masters', false], 'whm_limit' => ['WHM resellers', 'whms', false], 'cpanel_limit' => ['cPanel accounts', 'cpanel', false],
            'disk_mb' => ['Disk space', 'disk_mb', true], 'bw_mb' => ['Bandwidth', 'bw_mb', true]];
        $dl  = '';
        foreach ($map as $k => $m) {
            if (!in_array($k, Hierarchy::LIMIT_KEYS[$c->tier], true)) {
                continue;
            }
            $dl .= '<div><dt>' . self::h($m[0]) . '</dt><dd>' . self::meter((float)$u[$m[1]], $l[$k] ?? null, $m[2]) . '</dd></div>';
        }
        return '<section class="card"><div class="card-h"><div><h2>Your allowance</h2><p>A new reseller can only receive what you have left.</p></div></div><div class="card-b"><dl class="dl">' . $dl . '</dl></div></section>';
    }

    private static function edit(Context $c): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        if (!$hz->isManaged($user)) {
            return self::notAllowed($c);
        }
        $rec  = $hz->record($user);
        $tier = (string)$rec['tier'];
        $acct = $hz->snapshot()->accounts[$user] ?? ['domain' => '', 'suspended' => false];
        $susp = !empty($acct['suspended']) || !empty($rec['suspended']);
        $l    = (array)($rec['limits'] ?? []);
        $u    = self::usage($c, $user);
        $q    = '&amp;user=' . rawurlencode($user);

        $form = '<div class="stack">'
            . (!empty($rec['auto']) ? '<div class="note warn" style="margin:0">' . self::icon('info') . '<div><b>Limits not set here yet</b>This WHM reseller was found on the server. Its current WHM limits stay in place until you save this form, which applies the limits below.</div></div>' : '')
            . '<section class="card"><div class="card-b"><div class="profile">' . self::avatar($user, 't-' . $tier) . '<div><b>' . self::h($user) . '</b><div class="meta">'
            . self::tierPill($tier) . self::statusPill($susp) . '<span>' . self::h((string)$acct['domain']) . '</span><span>· under ' . self::h($hz->parent($user)) . '</span></div></div></div></div></section>'
            . self::section('Ownership and privileges', '', '<div class="grid2">' . self::ownerRow($c, self::val($c, 'owner', (string)($rec['owner_mode'] ?? 'self')))
                . self::aclRow($c, self::val($c, 'acl', (string)($rec['acl'] ?? '')), false) . '</div>')
            . self::section('Limits', 'Leave a limit empty for unlimited. Limits cover the reseller’s whole branch.', self::limitRows($c, $tier, $l))
            . ($c->isRoot && $tier !== 'whm' ? self::section('Extra tools', 'Root decides which tools this reseller may use for its branch.',
                self::toggle('perm_backup', 'Backups', 'Back up, download and restore accounts in its branch.', $c->refill ? $c->req->post('perm_backup') === '1' : !empty($rec['perms']['backup']))
                . self::toggle('perm_transfer', 'Transfers', 'Copy accounts in from other cPanel servers.', $c->refill ? $c->req->post('perm_transfer') === '1' : !empty($rec['perms']['transfer']))) : '')
            . '</div>';

        $use = '';
        if ($tier === 'alpha') {
            $use .= '<div><dt>Master resellers</dt><dd>' . self::meter($u['masters'], $l['master_limit'] ?? null) . '</dd></div>';
        }
        if ($tier !== 'whm') {
            $use .= '<div><dt>WHM resellers</dt><dd>' . self::meter($u['whms'], $l['whm_limit'] ?? null) . '</dd></div>';
        }
        $use .= '<div><dt>cPanel accounts</dt><dd>' . self::meter($u['cpanel'], $l['cpanel_limit'] ?? null) . '</dd></div>'
            . '<div><dt>Disk space</dt><dd>' . self::meter($u['disk_mb'], $l['disk_mb'] ?? null, true) . '</dd></div>'
            . '<div><dt>Bandwidth this month</dt><dd>' . self::meter($u['bw_mb'], $l['bw_mb'] ?? null, true) . '</dd></div>';

        $links = '<a href="app.cgi?view=accounts' . $q . '">' . self::icon('list') . 'View owned accounts</a>';
        foreach (['alpha', 'master', 'whm'] as $to) {
            if (Service::canChangeTier($c->tier, $tier, $to)) {
                $upgrade = array_search($to, Validate::TIERS, true) < array_search($tier, Validate::TIERS, true);
                $links  .= '<a href="app.cgi?view=tier' . $q . '&amp;to=' . $to . '">' . self::icon($upgrade ? 'up' : 'down') . ($upgrade ? 'Upgrade' : 'Downgrade') . ' to ' . Hierarchy::TIER_NAMES[$to] . '</a>';
            }
        }
        $links .= $susp ? '<a href="app.cgi?view=unsuspend' . $q . '">' . self::icon('play') . 'Unsuspend</a>' : '<a href="app.cgi?view=suspend' . $q . '">' . self::icon('pause') . 'Suspend</a>';
        $links .= '<a class="dng" href="app.cgi?view=remove' . $q . '">' . self::icon('userx') . 'Remove reseller rights</a>';

        $body = '<form method="post" action="app.cgi?view=edit' . $q . '">' . self::hidden($c, 'edit') . '<input type="hidden" name="user" value="' . self::h($user) . '">'
            . '<div class="split"><div>' . $form
            . '<div class="formfoot"><a class="btn sec" href="' . self::listUrl($tier) . '">Cancel</a><button class="btn pri" type="submit">' . self::icon('ok') . 'Save changes</button></div></div>'
            . '<aside class="stack"><section class="card"><div class="card-h"><div><h2>Usage</h2><p>This reseller’s whole branch.</p></div></div><div class="card-b"><dl class="dl">' . $use . '</dl></div></section>'
            . '<section class="card"><div class="card-h"><div><h2>Actions</h2></div></div><div class="card-b links" style="padding-top:8px;padding-bottom:8px">' . $links . '</div></section></aside></div></form>';
        return self::layout($c, 'Manage ' . $user, $body, ['back' => self::listUrl($tier), 'tab' => 'list-' . $tier, 'sub' => self::h(Hierarchy::TIER_NAMES[$tier] . ' reseller · ' . (string)$acct['domain'])]);
    }

    /** @param string[] $parents */
    private static function parentRow(Context $c, array $parents, string $current): string
    {
        $opts = '';
        foreach ($parents as $p) {
            $label = $p === 'root' ? 'root (top level)' : $p . ' (' . Hierarchy::TIER_NAMES[(string)$c->hz->tier($p)] . ')';
            $opts .= '<option value="' . self::h($p) . '"' . ($p === $current ? ' selected' : '') . '>' . self::h($label) . '</option>';
        }
        return self::field('parent', 'Place under', '<select id="parent" name="parent">' . $opts . '</select>', 'Whose limits this reseller counts against.');
    }

    private static function ownerRow(Context $c, string $current, string $name = 'owner', string $label = 'Account owner'): string
    {
        $labels = ['self' => 'The reseller owns its own account', 'parent' => 'The reseller above owns it'];
        if ($c->isRoot) {
            $labels['root'] = 'root owns it';
        }
        $opts = '';
        foreach ($labels as $k => $v) {
            $opts .= '<option value="' . $k . '"' . ($k === $current ? ' selected' : '') . '>' . self::h($v) . '</option>';
        }
        return self::field($name, $label, '<select id="' . $name . '" name="' . $name . '">' . $opts . '</select>', 'Who owns the reseller’s own cPanel account.');
    }

    private static function aclRow(Context $c, string $current, bool $isNew, string $name = 'acl', string $label = 'ACL list', string $hint = 'The WHM privileges this reseller gets.'): string
    {
        $settings = $c->hz->snapshot()->state['settings'];
        $names    = $c->isRoot ? Acl::lists() : (array)$settings['allowed_acls'];
        $opts     = '<option value="">' . ($isNew ? 'None' : 'Keep current') . '</option>';
        if (!$isNew && $current !== '' && !in_array($current, $names, true)) {
            $names[] = $current;
        }
        foreach ($names as $n) {
            $n     = (string)$n;
            $root  = in_array('all', Acl::privileges($n), true);
            $opts .= '<option value="' . self::h($n) . '"' . ($n === $current ? ' selected' : '') . '>' . self::h($n . ($root ? ' — root access!' : '')) . '</option>';
        }
        return self::field($name, $label, '<select id="' . $name . '" name="' . $name . '">' . $opts . '</select>', $hint);
    }

    /** @param array<string,mixed> $limits */
    private static function limitRows(Context $c, string $tier, array $limits): string
    {
        $out  = '';
        $mine = $c->isRoot ? [] : (array)($c->hz->record($c->user)['limits'] ?? []);
        foreach (Hierarchy::LIMIT_KEYS[$tier] as $k) {
            $cur   = array_key_exists($k, $limits) && $limits[$k] !== null ? (string)$limits[$k] : '';
            $max   = isset($mine[$k]) ? (int)$mine[$k] : null;
            $isMb  = $k === 'disk_mb' || $k === 'bw_mb';
            $label = str_replace(' (MB)', '', Hierarchy::LIMIT_LABELS[$k]);
            // A reseller can only hand out what it has, so its own limit is the ceiling.
            $hint  = self::LIMIT_HINTS[$k] . ($max === null ? '.' : ' — up to ' . ($isMb ? self::mb((float)$max) . ' (' . number_format($max) . ' MB)' : number_format($max)) . ', your limit.');
            $input = '<input type="number" min="0" step="1" inputmode="numeric"' . ($max === null ? '' : ' max="' . $max . '" required') . ' id="' . $k . '" name="' . $k . '" value="'
                . self::h(self::val($c, $k, $cur)) . '" placeholder="' . ($max === null ? 'Unlimited' : '0') . '">';
            $out  .= self::field($k, $label, $isMb ? '<div class="inp">' . $input . '<span class="suf">MB</span></div>' : $input, $hint);
        }
        $on = function (string $k) use ($c, $limits): bool {
            return $c->refill ? $c->req->post($k) === '1' : !empty($limits[$k]);
        };
        return '<div class="grid2">' . $out . '</div><hr class="divider">'
            . self::toggle('oversell_disk', 'Allow disk overselling', 'Package disk quotas may add up to more than the disk limit.', $on('oversell_disk'))
            . self::toggle('oversell_bw', 'Allow bandwidth overselling', 'Package bandwidth may add up to more than the bandwidth limit.', $on('oversell_bw'));
    }

    // --------------------------------------------------------- confirm pages

    private static function confirmPage(Context $c, string $title, string $icon, string $tone, string $heading, string $lead, string $inner, string $tier = ''): string
    {
        $inner = str_replace('<a class="btn sec" href="app.cgi">Cancel</a>', '<a class="btn sec" href="' . self::listUrl($tier) . '">Cancel</a>', $inner);
        $body = '<section class="card confirm"><div class="card-b"><div class="cf-h"><span class="ic big ' . $tone . '">' . self::icon($icon) . '</span>'
            . '<div><h2>' . self::h($heading) . '</h2><p>' . $lead . '</p></div></div>' . $inner . '</div></section>';
        return self::layout($c, $title, $body, ['back' => self::listUrl($tier), 'tab' => $tier !== '' ? 'list-' . $tier : 'dashboard']);
    }

    /** @param string[] $users */
    private static function chips(array $users): string
    {
        $out = '';
        foreach ($users as $u) {
            $out .= '<span class="chip">' . self::h($u) . '</span>';
        }
        return '<div class="chips">' . $out . '</div>';
    }

    private static function tierChange(Context $c): string
    {
        $user = $c->req->get('user');
        $to   = $c->req->get('to');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user) || !in_array($to, Validate::TIERS, true)) {
            return self::notAllowed($c);
        }
        $from = (string)$hz->tier($user);
        if (!Service::canChangeTier($c->tier, $from, $to)) {
            return self::notAllowed($c);
        }
        $moving = [];
        foreach ($hz->children($user) as $child) {
            if (!in_array($to, Hierarchy::PARENT_TIERS[(string)$hz->tier($child)], true)) {
                $moving[] = $child;
            }
        }
        $upgrade = array_search($to, Validate::TIERS, true) < array_search($from, Validate::TIERS, true);
        $items   = '<li>' . self::icon('sliders') . '<div>Limits that still apply are kept. Review them on the Manage page afterwards.</div></li>';
        if ($moving) {
            $items = '<li>' . self::icon('users') . '<div>These resellers cannot stay under a ' . Hierarchy::TIER_NAMES[$to] . ' reseller and will move up one level:' . self::chips($moving) . '</div></li>' . $items;
        }
        $inner = '<form method="post" action="app.cgi?view=tier&amp;user=' . rawurlencode($user) . '&amp;to=' . $to . '">' . self::hidden($c, 'tier')
            . '<input type="hidden" name="user" value="' . self::h($user) . '"><input type="hidden" name="to" value="' . $to . '">'
            . '<div class="flow">' . self::tierPill($from) . self::icon('arrow') . self::tierPill($to) . '</div>'
            . '<ul class="impact">' . $items . '</ul>'
            . '<div class="cf-foot"><a class="btn sec" href="app.cgi">Cancel</a><button class="btn pri" type="submit">' . self::icon($upgrade ? 'up' : 'down') . ($upgrade ? 'Upgrade' : 'Downgrade') . ' to ' . Hierarchy::TIER_NAMES[$to] . '</button></div></form>';
        return self::confirmPage($c, 'Change reseller type', $upgrade ? 'up' : 'down', 't-' . $to, ($upgrade ? 'Upgrade ' : 'Downgrade ') . $user,
            'Change <strong>' . self::h($user) . '</strong> from a ' . Hierarchy::TIER_NAMES[$from] . ' to a ' . Hierarchy::TIER_NAMES[$to] . ' reseller.', $inner, $from);
    }

    private static function remove(Context $c): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        $parent   = $hz->parent($user);
        $accounts = $hz->ownedAccounts($user);
        $children = $hz->children($user);
        $n        = count($accounts);
        $items    = '<li>' . self::icon('user') . '<div>The account becomes an ordinary cPanel account. Its website, email and files are not touched.</div></li>'
            . '<li>' . self::icon('list') . '<div>' . $n . ' account' . ($n === 1 ? '' : 's') . ' it owns will move to <strong>' . self::h($parent) . '</strong>.</div></li>';
        if ($children) {
            $items .= '<li>' . self::icon('users') . '<div>Resellers under it move up to <strong>' . self::h($parent) . '</strong>:' . self::chips($children) . '</div></li>';
        }
        $inner = '<form method="post" action="app.cgi?view=remove&amp;user=' . rawurlencode($user) . '" data-confirm="Remove reseller rights from ' . self::h($user) . '?">' . self::hidden($c, 'remove')
            . '<input type="hidden" name="user" value="' . self::h($user) . '"><input type="hidden" name="tier" value="' . self::h((string)$hz->tier($user)) . '"><ul class="impact">' . $items . '</ul>'
            . '<label class="check"><input type="checkbox" id="confirm" name="confirm" value="1"> I understand what will change</label>'
            . '<div class="cf-foot"><a class="btn sec" href="app.cgi">Cancel</a><button class="btn dng" type="submit" data-needs="confirm">' . self::icon('userx') . 'Remove reseller rights</button></div></form>';
        return self::confirmPage($c, 'Remove reseller rights', 'alert', 't-err', 'Remove reseller rights from ' . $user,
            'This cannot be undone from here. You can make the account a reseller again later.', $inner, (string)$hz->tier($user));
    }

    private static function suspend(Context $c, bool $on): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        $below = $hz->subtree($user);
        $word  = $on ? 'Suspend' : 'Unsuspend';
        $items = '<li>' . self::icon('user') . '<div><strong>' . self::h($user) . '</strong> and every account it owns.</div></li>';
        if ($below) {
            $items .= '<li>' . self::icon('users') . '<div>These resellers and all of their accounts:' . self::chips($below) . '</div></li>';
        }
        $inner = '<form method="post" action="app.cgi?view=' . ($on ? 'suspend' : 'unsuspend') . '&amp;user=' . rawurlencode($user) . '" data-confirm="' . $word . ' ' . self::h($user) . ' and everything under it?">'
            . self::hidden($c, $on ? 'suspend' : 'unsuspend') . '<input type="hidden" name="user" value="' . self::h($user) . '"><ul class="impact">' . $items . '</ul>'
            . ($on ? '<div style="margin-bottom:20px">' . self::field('reason', 'Reason', '<input type="text" id="reason" name="reason" maxlength="200" placeholder="For example: unpaid invoice">', 'Saved with the suspension and in the activity log.') . '</div>' : '')
            . '<div class="cf-foot"><a class="btn sec" href="app.cgi">Cancel</a><button class="btn ' . ($on ? 'dng' : 'pri') . '" type="submit">' . self::icon($on ? 'pause' : 'play') . $word . '</button></div></form>';
        return self::confirmPage($c, $word . ' reseller', $on ? 'pause' : 'play', $on ? 't-warn' : 't-ok', $word . ' ' . $user,
            $on ? 'Suspended sites stop serving and their owners cannot log in.' : 'Sites start serving again and their owners can log in.', $inner, (string)$hz->tier($user));
    }

    private static function accounts(Context $c): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        $snap  = $hz->snapshot();
        $rows  = '';
        $disk  = 0.0;
        $bw    = 0.0;
        $susp  = 0;
        $owned = $hz->ownedAccounts($user);
        foreach ($owned as $a) {
            $acct  = $snap->accounts[$a];
            $b     = $snap->bw[$a] ?? 0.0;
            $disk += $acct['disk_mb'];
            $bw   += $b;
            $susp += $acct['suspended'] ? 1 : 0;
            $isRes = $snap->resellers[$a] ?? false;
            $rows .= '<tr><td><div class="ident">' . self::avatar($a, $isRes ? 't-whm' : 't-plain') . '<span><b>' . self::h($a) . '</b><small>' . self::h($acct['domain']) . '</small></span></div></td>'
                . '<td>' . ($isRes ? '<span class="pill t-whm">Reseller</span>' : '<span class="pill t-plain">cPanel</span>') . '</td>'
                . '<td class="hide-sm">' . self::h($acct['plan']) . '</td><td class="nw">' . self::h(self::mb($acct['disk_mb'])) . '</td><td class="nw hide-sm">' . self::h(self::mb($b)) . '</td>'
                . '<td>' . self::statusPill((bool)$acct['suspended']) . '</td></tr>';
        }
        $n    = count($owned);
        $body = '<div class="kpis">' . self::kpi('Accounts', 'users', 't-acct', (string)$n, $susp . ' suspended')
            . self::kpi('Disk used', 'disk', 't-disk', self::h(self::mb($disk)), 'Across these accounts')
            . self::kpi('Bandwidth this month', 'transfer', 't-bw', self::h(self::mb($bw)), 'Across these accounts') . '</div>';
        if ($rows === '') {
            $body .= '<section class="card">' . self::emptyState('users', 'No accounts', 'This reseller does not own any accounts yet.') . '</section>';
        } else {
            $body .= '<section class="card" data-table="accts"><div class="card-h"><div><h2>Owned accounts</h2><p>Accounts whose owner is ' . self::h($user) . '.</p></div>'
                . '<div class="tools"><label class="search">' . self::icon('search') . '<input type="search" placeholder="Search accounts" aria-label="Search accounts"></label></div></div>'
                . '<div class="tw"><table class="tbl" id="accts"><thead><tr><th>Account</th><th>Type</th><th class="hide-sm">Package</th><th>Disk</th><th class="hide-sm">Bandwidth</th><th>Status</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
                . '<div id="accts-none" hidden>' . self::emptyState('search', 'No matches', 'No account matches this search.') . '</div></section>';
        }
        $ut = (string)$hz->tier($user);
        return self::layout($c, 'Accounts owned by ' . $user, $body, ['back' => self::listUrl($ut), 'tab' => $ut !== '' ? 'list-' . $ut : 'dashboard',
            'actions' => '<a class="btn sec" href="app.cgi?view=edit&amp;user=' . rawurlencode($user) . '">' . self::icon('edit') . 'Manage ' . self::h($user) . '</a>']);
    }

    // -------------------------------------------------------- root-only pages

    private static function settings(Context $c): string
    {
        $s       = $c->hz->snapshot()->state['settings'];
        $allowed = $c->refill ? $c->req->postList('allowed_acls') : (array)$s['allowed_acls'];
        $checks  = '';
        foreach (Acl::lists() as $n) {
            $privs   = Acl::privileges($n);
            $root    = in_array('all', $privs, true);
            $checks .= '<label class="opt"><input type="checkbox" name="allowed_acls[]" value="' . self::h($n) . '"' . (in_array($n, $allowed, true) ? ' checked' : '') . '>'
                . '<span><b>' . self::h($n) . '</b><small>' . ($root ? '<span class="pill st-off">Root access</span>' : count($privs) . ' privilege' . (count($privs) === 1 ? '' : 's')) . '</small></span></label>';
        }
        $checks = $checks === '' ? '<div class="note info" style="margin:0">' . self::icon('info') . '<div>No ACL lists saved yet. Create them in WHM under <b style="display:inline">Edit Reseller Nameservers and Privileges</b>.</div></div>'
            : '<div class="opts">' . $checks . '</div>';
        $deny = $c->refill ? $c->req->post('deny_root_acl') === '1' : !empty($s['deny_root_acl']);

        $body = '<form method="post" action="app.cgi?view=settings">' . self::hidden($c, 'settings') . '<div class="stack" style="max-width:900px">'
            . self::section('Defaults', 'Pre-filled when a new reseller is created.', '<div class="grid2">'
                . self::aclRow($c, self::val($c, 'default_acl', (string)$s['default_acl']), true, 'default_acl', 'Default ACL list', 'Used when none is chosen.')
                . self::ownerRow($c, self::val($c, 'default_owner', (string)$s['default_owner']), 'default_owner', 'Default account owner') . '</div>')
            . self::section('ACL lists resellers may give', 'Alpha and Master resellers can only assign the lists ticked here, and only privileges they hold themselves.', $checks)
            . self::section('Backups', 'Applies to every backup made through the plugin. Archives are kept in a root-only folder outside users’ homes.', '<div class="grid2">'
                . self::field('backup_retention_days', 'Days to keep backups', '<input type="number" min="1" max="90" id="backup_retention_days" name="backup_retention_days" value="' . self::h(self::val($c, 'backup_retention_days', (string)($s['backup_retention_days'] ?? 7))) . '">', '1 to 90 days.')
                . self::field('backup_max_per_account', 'Backups kept per account', '<input type="number" min="1" max="10" id="backup_max_per_account" name="backup_max_per_account" value="' . self::h(self::val($c, 'backup_max_per_account', (string)($s['backup_max_per_account'] ?? 3))) . '">', 'Older ones are deleted when a new one finishes.')
                . '</div>')
            . self::section('Security', '', self::toggle('deny_root_acl', 'Never give root access', 'Refuse any ACL list that includes the “all” privilege, even when root assigns it.', $deny))
            . '<div class="formfoot" style="margin-top:0"><button class="btn pri" type="submit">' . self::icon('ok') . 'Save settings</button></div></div></form>';
        return self::layout($c, 'Settings', $body, ['tab' => 'settings', 'sub' => 'Defaults and safety rules for every reseller.']);
    }

    private static function log(Context $c): string
    {
        $rows = '';
        foreach (Audit::tail($c->dataDir, 300) as $e) {
            $ok    = !empty($e['ok']);
            $time  = (string)($e['time'] ?? '');
            $ts    = strtotime($time);
            $rows .= '<tr><td class="nw" title="' . self::h($time) . '">' . self::h($ts ? date('d M Y, H:i:s', $ts) : $time) . '</td><td><b style="color:var(--ink)">' . self::h((string)($e['actor'] ?? '')) . '</b></td>'
                . '<td class="mono hide-sm">' . self::h((string)($e['ip'] ?? '')) . '</td><td><span class="chip">' . self::h((string)($e['action'] ?? '')) . '</span></td>'
                . '<td>' . self::h((string)($e['target'] ?? '')) . '</td><td>' . ($ok ? '<span class="pill st-ok"><i class="dot"></i>OK</span>' : '<span class="pill st-off"><i class="dot"></i>Failed</span>') . '</td>'
                . '<td class="det hide-md">' . self::h((string)($e['detail'] ?? '')) . '</td></tr>';
        }
        $body = $rows === '' ? '<section class="card">' . self::emptyState('activity', 'Nothing logged yet', 'Every change made through this plugin will appear here.') . '</section>'
            : '<section class="card" data-table="log"><div class="card-h"><div><h2>Recent activity</h2><p>The latest 300 entries, newest first.</p></div>'
                . '<div class="tools"><label class="search">' . self::icon('search') . '<input type="search" placeholder="Search the log" aria-label="Search the log"></label></div></div>'
                . '<div class="tw"><table class="tbl" id="log"><thead><tr><th>Time</th><th>User</th><th class="hide-sm">IP address</th><th>Action</th><th>Target</th><th>Result</th><th class="hide-md">Detail</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
                . '<div id="log-none" hidden>' . self::emptyState('search', 'No matches', 'No entry matches this search.') . '</div></section>';
        return self::layout($c, 'Activity log', $body, ['tab' => 'log', 'sub' => 'Who changed what, when and from where.']);
    }

    private static function notAllowed(Context $c): string
    {
        return self::layout($c, 'Not available', '<section class="card">' . self::emptyState('lock', 'Not available', 'That reseller does not exist or you do not manage it.') . '</section>', ['back' => 'app.cgi']);
    }
}
