<?php

namespace Light\Framework\Controller;

use GraphQL\Error\UserError;
use Light\Framework\App;
use Light\Framework\Model\EventLog;
use Light\Framework\Model\User;
use Light\Framework\Type\Revision;
use TheCodingMachine\GraphQLite\Annotations\Autowire;
use TheCodingMachine\GraphQLite\Annotations\InjectUser;
use TheCodingMachine\GraphQLite\Annotations\Logged;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\Right;

class RevisionController
{
    /** @param string[] $fields */
    #[Mutation]
    #[Logged]
    #[Right("revision.restore")]
    public function restoreRevision(int $revision_id, array $fields, #[Autowire] App $app, #[InjectUser] User $user): bool
    {
        $event = EventLog::Get($revision_id);
        $registry = $app->getRevisionRegistry();
        $record = $event && $event->action === 'Update' && is_string($event->class)
            && filter_var($event->id, FILTER_VALIDATE_INT) !== false
            ? $registry->load($event->class, (int) $event->id)
            : null;
        if (!$record || !$record->canRead($user) || !$record->canUpdate($user)) {
            throw new UserError('Revision is unavailable.');
        }

        $allowed = $registry->restorableFields($record);
        if ($fields === [] || array_diff($fields, $allowed)) {
            throw new UserError('One or more selected fields cannot be restored.');
        }

        $previous = array_intersect_key((array) $event->getSource(), array_fill_keys($fields, true));
        if (array_diff($fields, array_keys($previous))) {
            throw new UserError('One or more selected fields are missing from this revision.');
        }

        $record->bind($previous)->save();
        return true;
    }

    #[Logged]
    #[Query(outputType: "[Revision]")]
    #[Right("revision.read")]
    public function getRevisionsByModel(string $model_class, int $model_id, #[Autowire] App $app, #[InjectUser] User $user): array
    {
        $registry = $app->getRevisionRegistry();
        $record = $registry->load($model_class, $model_id);
        if (!$record || !$record->canRead($user)) {
            throw new UserError('Revision is unavailable.');
        }

        $fields = $registry->readableFields($model_class);
        $events = EventLog::Query(['class' => $model_class, 'id' => $model_id, 'action' => 'Update'])
            ->sort('created_time:desc,eventlog_id:desc')->toArray();
        $restorableFields = $record->canUpdate($user) && $user->isGranted($app, 'revision.restore')
            ? $registry->restorableFields($record)
            : [];
        return array_map(static fn (EventLog $event) => new Revision($event, $fields, $restorableFields), $events);
    }
}
