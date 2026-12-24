<?php

namespace App\Console\Commands;

use App\WebSocket\NodeWorker;
use Illuminate\Console\Command;

class NodeWebSocketServer extends Command
{
    protected $signature = 'ws-server
        {action=start : start | stop | restart | reload | status}
        {--d : Start in daemon mode}
        {--host=127.0.0.1 : Listen address}
        {--port=8076 : Listen port}';

    protected $description = 'Start the WebSocket server for node-panel synchronization';

    public function handle(): int
    {
        global $argv;
        $action = $this->argument('action');

        // F-P-02-05: the action is written into $argv for Workerman to
        // parse, so it must be one of the documented lifecycle values;
        // anything else is refused before it reaches the parser. The
        // command also reports an exit code like every other command.
        if (!in_array($action, ['start', 'stop', 'restart', 'reload', 'status'], true)) {
            $this->error("invalid action: {$action} (expected start|stop|restart|reload|status)");
            return self::FAILURE;
        }

        $argv[1] = $action;
        if ($this->option('d')) {
            $argv[2] = '-d';
        }

        $host = $this->option('host');
        $port = $this->option('port');

        $worker = new NodeWorker($host, $port);
        $worker->run();
        return self::SUCCESS;
    }
}
