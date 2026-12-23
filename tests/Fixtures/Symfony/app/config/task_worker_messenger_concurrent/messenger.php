<?php

/**
 * The queues of task_worker_messenger, served by one consumer here.
 */

declare(strict_types=1);

return require __DIR__ . '/../task_worker_messenger/messenger.php';
