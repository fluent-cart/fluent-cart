<?php

namespace Tests\Support\Traits;

/**
 * Runs code that ends the request with die() (wp_send_json() outside AJAX) in a
 * forked child, so `finally` blocks are skipped and shutdown functions run, as in
 * a real request. The child shares the parent's DB session, so a MySQL named lock
 * it takes or releases is the parent's too.
 *
 * The child must end through killChildAtShutdown(), registered after the shutdown
 * functions under test: SIGKILL stops PHP before any destructor closes the shared
 * connection.
 */
trait RunsDyingRequests
{
    /**
     * @return int the signal that ended the child: SIGKILL when it died and every
     *             shutdown function ran, SIGUSR1 when $request returned or threw
     */
    protected function runDyingRequest(callable $request): int
    {
        // A clear failure, not a skip: the no-skip lint forbids skipped cases.
        foreach (['pcntl_fork', 'pcntl_waitpid', 'pcntl_wifsignaled', 'pcntl_wtermsig', 'posix_kill'] as $function) {
            if (!function_exists($function)) {
                $this->fail('This test forks a child process and needs the pcntl and posix PHP extensions (CLI): ' . $function . '() is not available. Enable them to run it.');
            }
        }

        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('pcntl_fork() failed');
        }

        if ($pid === 0) {
            $this->letCodeceptionSkipItsShutdownExit();
            // WordPress flushes every output buffer at shutdown; the child's answer is not test output
            remove_action('shutdown', 'wp_ob_end_flush_all', 1);
            ob_start();
            try {
                $request();
            } catch (\Throwable $e) {
                // the parent sees SIGUSR1: the request did not die
            }
            posix_kill(getmypid(), SIGUSR1);
        }

        pcntl_waitpid($pid, $status);

        return pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : 0;
    }

    protected function killChildAtShutdown(): void
    {
        register_shutdown_function(function () {
            posix_kill(getmypid(), SIGKILL);
        });
    }

    // Codeception's shutdown handler exits when the suite has not finished, and an
    // exit there skips every later shutdown function.
    private function letCodeceptionSkipItsShutdownExit(): void
    {
        $handler = set_error_handler(function () {
            return false;
        });
        restore_error_handler();

        $owner = $handler instanceof \Closure ? (new \ReflectionFunction($handler))->getClosureThis() : null;
        if (!$owner instanceof \Codeception\Subscriber\ErrorHandler) {
            posix_kill(getmypid(), SIGUSR2);
        }

        $finished = new \ReflectionProperty($owner, 'suiteFinished');
        $finished->setAccessible(true);
        $finished->setValue($owner, true);
    }
}
