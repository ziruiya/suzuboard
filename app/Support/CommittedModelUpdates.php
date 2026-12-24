<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitted;
use WeakMap;

class CommittedModelUpdates
{
    private WeakMap $pending;
    private int $sequence = 0;

    public function __construct()
    {
        $this->pending = new WeakMap();
    }

    public function record(Model $model, array $original, array $changed, callable $notify): void
    {
        $connection = $model->getConnection();
        $id = $model->getKey();
        // F-P-34-08: an unsaved model has no key; keying it as "Class:"
        // would merge every unsaved instance of the class into one
        // pending entry whose original/changed/notify overwrite each
        // other. Fall back to the instance identity so distinct unsaved
        // models never share a pending slot.
        $key = $model::class . ':' . ($id ?? 'obj' . spl_object_id($model));
        $sequence = ++$this->sequence;
        $readFinal = fn () => $model->newQuery()->useWritePdo()->find($id);
        $registering = true;

        $connection->afterCommit(function () use (
            $connection, $key, $sequence, $original, $changed, $notify, $readFinal, &$registering
        ) {
            if ($registering) {
                if ($final = $readFinal()) {
                    $notify($final, $original, $changed);
                }
                return;
            }

            // Only committed savepoints contribute. Laravel can run an inner
            // savepoint's callbacks before earlier callbacks on the outer transaction.
            $updates = $this->pending[$connection] ?? [];
            $previous = $updates[$key] ?? null;
            $updates[$key] = [
                'sequence' => min($sequence, $previous['sequence'] ?? $sequence),
                'original' => $previous && $previous['sequence'] < $sequence ? $previous['original'] : $original,
                'changed' => $changed + ($previous['changed'] ?? []),
                'notify' => $notify,
                'readFinal' => $readFinal,
            ];
            $this->pending[$connection] = $updates;
        });

        $registering = false;
    }

    public function flush(TransactionCommitted $event): void
    {
        $updates = $this->pending[$event->connection] ?? [];
        unset($this->pending[$event->connection]);

        // F-P-34-06: record() kept the earliest sequence per key precisely
        // so delivery can follow commit order; honour it here instead of
        // raw insertion order (an inner savepoint's callback can register
        // before an outer one).
        uasort($updates, fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']);

        foreach ($updates as $update) {
            try {
                if ($final = ($update['readFinal'])()) {
                    ($update['notify'])($final, $update['original'], $update['changed']);
                }
            } catch (\Throwable $e) {
                // F-P-34-07: one failing notification must not silently
                // drop the remaining committed updates. Report and keep
                // delivering the rest.
                report($e);
            }
        }
    }
}
