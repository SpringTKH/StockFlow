<?php

namespace App\Http\Requests;

use App\Services\ProductImageService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class UploadProductImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'image' => ['required', 'file', 'max:2048'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allKeys = array_unique(array_merge(
                array_keys($this->request->all()),
                array_keys($this->files->all()),
            ));

            foreach ($allKeys as $field) {
                if (! is_string($field) || $field !== 'image') {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }

            if ($validator->errors()->has('image')) {
                return;
            }

            $file = $this->file('image');
            if (! $file instanceof UploadedFile) {
                return;
            }

            try {
                app(ProductImageService::class)->inspectUploadedFile($file);
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        });
    }

    public function imageFile(): UploadedFile
    {
        /** @var UploadedFile $file */
        $file = $this->file('image');

        return $file;
    }
}
