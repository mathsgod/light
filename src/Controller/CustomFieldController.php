<?php

namespace Light\Framework\Controller;

use GraphQL\Error\UserError;
use Light\Framework\App;
use Light\Framework\Model\CustomField;
use Light\Framework\GraphQL\Annotations\LoadModel;
use TheCodingMachine\GraphQLite\Annotations\Autowire;
use TheCodingMachine\GraphQLite\Annotations\Security;
use TheCodingMachine\GraphQLite\Annotations\InjectUser;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Right;
use TheCodingMachine\GraphQLite\Annotations\Logged;
use TheCodingMachine\GraphQLite\Annotations\UseInputType;


class CustomFieldController
{

    #[Query]
    #[Logged]
    /**
     * @return \Light\Framework\Model\CustomField[]
     * @param ?mixed $filters
     */
    #[Right("custom_field.list")]
    public function listCustomField(#[InjectUser] \Light\Framework\Model\User $user, $filters = null,  ?string $sort = ''): \Light\Db\Query
    {
        return CustomField::Query()->filters($filters)->sort($sort);
    }

    #[Mutation]
    #[Logged]
    #[Right("custom_field.add")]
    public function addCustomField(
        \Light\Framework\Input\CustomField $data,
        #[InjectUser] \Light\Framework\Model\User $user,
        #[Autowire] App $app,
    ): int
    {
        $obj = CustomField::Create();
        $obj->bind($data);
        $registry = $app->getCustomFieldRegistry();
        $types = $registry->types((string) $obj->model);
        if ($types !== [] && is_string($obj->name)) {
            $schema = $app->getSchemaFactory()->createSchema();
            foreach ($types as $type) {
                if ($schema->getType($type)->hasField($obj->name)) {
                    throw new UserError('A field with this name already exists.');
                }
            }
        }
        $obj->addColumn($registry->modelClass((string) $obj->model));
        return $obj->custom_field_id;
    }

    #[Mutation]
    #[Logged]
    #[Right("custom_field.update")]
    #[Security('obj.canUpdate(user)', failWith: false)]
    public function updateCustomField(
        #[LoadModel] CustomField $obj,
        #[UseInputType(inputType: "UpdateCustomFieldInput")] \Light\Framework\Input\CustomField $data,
    ): bool
    {
        foreach (['model', 'name', 'type'] as $key) {
            if ($data->{$key} !== \TheCodingMachine\GraphQLite\Undefined::VALUE && $data->{$key} !== $obj->{$key}) {
                throw new UserError('The model, name and type of a custom field cannot be changed here.');
            }
        }
        $obj->bind($data);
        $obj->save();
        return true;
    }

    #[Mutation]
    #[Logged]
    #[Right("custom_field.delete")]
    #[Security('obj.canDelete(user)', failWith: false)]
    public function deleteCustomField(#[LoadModel] CustomField $obj): bool
    {
        $obj->delete();
        return true;
    }
}
