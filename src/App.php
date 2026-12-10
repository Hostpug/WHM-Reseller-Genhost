<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** Turns a WHM request into a page. */
final class App
{
    public static function run(): void
    {
        $req = Request::fromGlobals();
        if ($req->get('view') === 'download') {
            if (self::download($req, (string)(getenv('REMOTE_USER') ?: ''))) {
                return;
            }
        }
        $html = self::handle(
            $req,
            (string)(getenv('REMOTE_USER') ?: ''),
            (string)(getenv('cp_security_token') ?: ''),
            (string)(getenv('REMOTE_ADDR') ?: '')
        );
        Response::send($html);
    }

    /**
     * Streams a finished backup. Returns false (and the normal page explains)
     * when the user may not have it.
     */
    public static function download(Request $req, string $user): bool
    {
        try {
            if ($user !== 'root' && !Validate::isUsername($user)) {
                return false;
            }
            $store  = new Store(Config::dataDir());
            $state  = $store->load();
            $isRoot = $user === 'root' || in_array('all', Acl::resellerPrivileges($user), true);
            $tier   = $isRoot ? 'root' : (string)($state['resellers'][$user]['tier'] ?? '');
            if (!$isRoot && (!in_array($tier, ['alpha', 'master'], true) || !empty($state['resellers'][$user]['suspended']))) {
                return false;
            }
            if (!Service::can($state, $user, $isRoot, 'backup')) {
                return false;
            }
            $job  = (new Jobs($store->dir()))->get($req->get('id'));
            $path = $job ? Jobs::archivePath($job) : null;
            if ($job === null || $path === null) {
                return false;
            }
            $hz = new Hierarchy(Snapshot::build(new WhmApi($store->dir() . '/cache'), $state));
            if (!Service::canSeeBackup($hz, $job, $user, $isRoot)) {
                return false;
            }
            (new Audit($store->dir(), $user, (string)(getenv('REMOTE_ADDR') ?: '')))->record('download', (string)$job['account'], true, 'Downloaded backup ' . $job['id'] . '.');
            $name = 'cpmove-' . $job['account'] . '-' . date('Ymd-Hi', (int)($job['finished'] ?? $job['created'])) . '.tar.gz';
            Response::sendFile($path, $name, 'application/gzip');
            return true;
        } catch (\Throwable $e) {
            error_log('[' . Config::APP_NAME . '] download: ' . $e->getMessage());
            return false;
        }
    }

    public static function handle(Request $req, string $user, string $session, string $ip): string
    {
        try {
            // cpsrvd sets REMOTE_USER after WHM login; without it there is no one to serve.
            if ($user !== 'root' && !Validate::isUsername($user)) {
                return View::message('Not logged in', 'Open this page from inside WHM.');
            }
            $store = new Store(Config::dataDir());
            $store->ensureDir();
            ini_set('log_errors', '1');
            ini_set('error_log', $store->dir() . '/error.log');

            $state  = $store->load();
            $isRoot = $user === 'root' || in_array('all', Acl::resellerPrivileges($user), true);
            $tier   = $isRoot ? 'root' : (string)($state['resellers'][$user]['tier'] ?? '');
            if (!$isRoot && !in_array($tier, ['alpha', 'master'], true)) {
                return View::message('Not available', 'This tool is for Alpha and Master resellers. Ask your provider if you need sub-reseller rights.');
            }
            if (!$isRoot && !empty($state['resellers'][$user]['suspended'])) {
                return View::message('Account suspended', 'Your reseller account is suspended.');
            }

            $api   = new WhmApi($store->dir() . '/cache');
            if ($req->get('refresh') === '1') {
                $api->forget(true);
            }
            $audit = new Audit($store->dir(), $user, $ip);
            $csrf  = new Csrf(Csrf::loadSecret($store->dir()), $user, $session);
            $svc   = new Service($api, $store, $audit, $user, $isRoot, $tier);
            // Every WHM reseller shows up as a WHM reseller without an extra step.
            if ($svc->importUnmanaged(Snapshot::build($api, $state))) {
                PackageExt::sync($store->load());
            }

            $view   = $req->get('view', 'dashboard');
            $flash  = null;
            $refill = false;
            $listTier = '';
            if ($req->method === 'POST') {
                if (!$csrf->verify($req->post('csrf'))) {
                    $flash  = ['err', 'This form has expired. Reload the page and try again.'];
                    $refill = true;
                } else {
                    try {
                        $action = $req->post('action');
                        $flash  = ['ok', $svc->dispatch($action, $req)];
                        $toolViews = ['settings' => 'settings', 'move_account' => 'move', 'move_reseller' => 'move', 'backup' => 'backups',
                            'restore' => 'backups', 'backup_delete' => 'backups', 'transfer' => 'transfers'];
                        $view  = $toolViews[$action] ?? 'list';
                        PackageExt::sync($store->load());
                        // Back to the list the reseller is now in (or was in, after a removal).
                        $after = (string)($store->load()['resellers'][$req->post('user')]['tier'] ?? $req->post('tier'));
                        $listTier = in_array($after, Validate::TIERS, true) ? $after : '';
                    } catch (UserError $e) {
                        $flash  = ['err', $e->getMessage()];
                        $refill = true;
                    } catch (WhmApiException $e) {
                        $flash  = ['err', 'WHM refused the change: ' . $e->getMessage()];
                        $refill = true;
                    }
                }
            }

            if ($req->method === 'POST') {
                // Something may have changed: read the server again.
                $api->forget(true);
            }
            $c          = new Context();
            $c->user    = $user;
            $c->isRoot  = $isRoot;
            $c->tier    = $tier;
            $c->hz      = new Hierarchy(Snapshot::build($api, $store->load()));
            $c->csrf    = $csrf->token();
            $c->flash   = $flash;
            $c->req     = $req;
            $c->refill  = $refill;
            $c->dataDir = $store->dir();
            $c->listTier = in_array($view, ['list', 'dashboard'], true) ? $listTier : '';
            $final = $store->load();
            $c->canBackup   = Service::can($final, $user, $isRoot, 'backup');
            $c->canTransfer = Service::can($final, $user, $isRoot, 'transfer');
            return View::render($view, $c);
        } catch (\Throwable $e) {
            error_log('[' . Config::APP_NAME . '] ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            return View::message('Something went wrong', 'The error was written to the plugin error log (' . Config::dataDir() . '/error.log).');
        }
    }
}
