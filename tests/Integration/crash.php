<?php

declare(strict_types=1);

// Crashes on purpose. run.sh uses it to make sure that a crash fails the suite.

require __DIR__.'/bootstrap.php';

throw new RuntimeException('Crashed on purpose.');
