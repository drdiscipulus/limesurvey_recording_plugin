<?php

// SPDX-License-Identifier: GPL-3.0-only

declare(strict_types=1);

use MediaRecordingUpload\Application;

require __DIR__ . '/../src/autoload.php';

$application = new Application();
$application->run();
