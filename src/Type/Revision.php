<?php

namespace Light\Framework\Type;

use Light\Framework\Model\User;
use Light\Framework\Model\EventLog;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\StrictUnifiedDiffOutputBuilder;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
class Revision
{
    public function __construct(private EventLog $eventlog, private array $fields, private array $restorableFields)
    {
    }

    #[Field]
    public function getCreatedTime(): string
    {
        return $this->eventlog->created_time;
    }

    #[Field(name: "revision_id")]
    public function getRevisionId(): int
    {
        return $this->eventlog->eventlog_id;
    }

    #[Field]
    public function getRevisionBy(): ?string
    {
        if ($this->eventlog->user_id) {
            $user = User::Get($this->eventlog->user_id);
            if ($user) {
                return $user->getName();
            }
        }
        return null;
    }

    #[Field(outputType: "mixed")]
    public function getContent()
    {
        $data = array_intersect_key((array) $this->eventlog->getSource(), array_fill_keys($this->fields, true));
        //sort by key
        ksort($data);
        return $data;
    }

    /** @return string[] */
    #[Field]
    public function getRestorableFields(): array
    {
        return array_values(array_intersect($this->restorableFields, array_keys($this->getContent())));
    }

    #[Field(outputType: "mixed")]
    public function getDelta()
    {
        $target = (array) $this->eventlog->getTarget();
        $delta = [];
        foreach ($this->getContent() as $key => $value) {
            if (array_key_exists($key, $target) && $value !== $target[$key]) {
                $delta[$key] = $target[$key];
            }
        }
        //sort by key
        ksort($delta);
        return $delta;
    }

    #[Field(outputType: "mixed")]
    public function getDiff()
    {
        $source = $this->getContent();
        $delta = $this->getDelta();
        $diff = [];


        $builder = new StrictUnifiedDiffOutputBuilder([
            'collapseRanges'      => true, // ranges of length one are rendered with the trailing `,1`
            'commonLineThreshold' => 6,    // number of same lines before ending a new hunk and creating a new one (if needed)
            'contextLines'        => 3,    // like `diff:  -u, -U NUM, --unified[=NUM]`, for patch/git apply compatibility best to keep at least @ 3
            'fromFile'            => 'Original',
            'fromFileDate'        => null,
            'toFile'              => 'New',
            'toFileDate'          => null,
        ]);
        $differ = new Differ($builder);
        foreach ($delta as $k => $v) {


            $format = static fn ($value): string => is_string($value)
                ? $value
                : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $diff[$k] = $differ->diff($format($source[$k]), $format($v));
        }
        return $diff;
    }
}
