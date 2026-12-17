<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    /**
     * @param  list<string>  $allowedFields
     */
    protected function rejectUnknownRequestFields(Request $request, array $allowedFields): void
    {
        $errors = [];

        $body = $request->isJson()
            ? $request->json()->all()
            : $request->request->all();

        foreach (array_keys($body) as $field) {
            if (! is_string($field) || ! in_array($field, $allowedFields, true)) {
                $errors[(string) $field] = 'Unknown request field.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<string>  $allowedParameters
     */
    protected function rejectUnknownQueryParameters(Request $request, array $allowedParameters): void
    {
        $errors = [];

        foreach (array_keys($request->query->all()) as $parameter) {
            if (! is_string($parameter) || ! in_array($parameter, $allowedParameters, true)) {
                $errors[(string) $parameter] = 'Unknown request field.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
