<?php

declare(strict_types=1);

namespace Light\Framework\Input;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Input;

#[Input]
final class ModelDefinitionField
{
    #[Field]
    public string $field_name;

    #[Field]
    public bool $readable;

    #[Field]
    public ?string $read_permission = null;

    #[Field]
    public ?bool $writable = null;

    #[Field]
    public ?string $write_permission = null;

    #[Field]
    public ?string $form_config = null;

    #[Field]
    public ?bool $sortable = null;

    #[Field]
    public ?bool $filterable = null;
}
