<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class FieldListProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        if (! FieldList::active()) {
            return Identity::anyEnabled()
                ? $record->with(context: Identity::scrub($record->context), extra: Identity::scrub($record->extra))
                : $record;
        }

        $internal = FieldList::isInternal($record->message);
        $kind = FieldList::writingKind($record->message);

        return $record->with(
            context: FieldList::apply($record->message, $record->context, $internal, $kind),
            extra: FieldList::apply($record->message, $record->extra, $internal, $kind),
        );
    }
}
