#!/usr/local/cpanel/3rdparty/bin/php -q
<?php
// GenHost Reseller Manager: the page WHM runs. The code lives outside the
// web folder (/usr/local/genhost-reseller) so none of it can be requested directly.
declare(strict_types=1);

require_once (getenv('GHR_SRC_DIR') ?: '/usr/local/genhost-reseller/src') . '/bootstrap.php';

\GenHost\Reseller\App::run();
