<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\Crypt;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiEditorOp;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Runs\EditorOpStore;

/** A reviewed change for a dirty editor can only be transferred to that form, never silently saved. */
final class EditorTransfer
{
    public static function draft(AiRun $run): array
    {
        return isset($run->context['draft'])
            ? json_decode(Crypt::decryptString($run->context['draft']), true, flags: JSON_THROW_ON_ERROR)
            : [];
    }

    public static function identify(AiRun $run, string $kind, ?int $id): ?array
    {
        $draft = self::draft($run);
        if (($draft['kind'] ?? '') !== $kind || ! isset($draft['stamp'])) {
            return null;
        }
        $editor = $run->context['editor'];
        if ($kind === 'settings') {
            if ($draft['screen'] !== 'values') {
                return null;
            }
        } elseif (! $id || ($editor[$kind.'_id'] ?? null) !== $id) {
            return null;
        }

        return ['kind' => $kind, 'id' => $id, 'stamp' => $draft['stamp']];
    }

    public static function stage(AiRun $run, AiChangeSet $set): array
    {
        $target = $set->base['editor'] ?? throw new ConnectionError('REVIEW_CHANGED');
        $kind = $target['kind'];
        $id = $target['id'];
        $args = $set->changes[0];
        $context = EditorContext::fromRequest(['kind' => $kind, 'screen' => 'values'] + $run->context['editor']);
        $op = match ($kind) {
            'action' => ['op' => 'update_action_code', 'payload' => ['action_id' => $id, 'code' => $args['code']]],
            'settings' => ['op' => 'set_global_values', 'payload' => ['values' => $args['values']]],
            'template','block' => ['op' => 'update_'.$kind.'_code', 'payload' => [$kind.'_id' => $id] + $args['code']],
        };
        $op['stamp'] = $target['stamp'];
        $record = app(EditorOpStore::class)->record($run, $context, $op) ?? throw new ConnectionError('REVIEW_CHANGED');
        $set->forceFill(['status' => AiChangeSet::STAGED, 'recovery' => ['op_id' => $record->id]])->save();

        return self::receipt($set);
    }

    public static function receipt(AiChangeSet $set): array
    {
        $record = AiEditorOp::where('run_id', $set->run_id)->findOrFail($set->recovery['op_id']);

        return ['status' => AiChangeSet::STAGED, 'editor_op' => $record->op + ['op_id' => $record->id,
            'target' => ['type' => $record->target_type, 'id' => $record->target_id]]];
    }
}
