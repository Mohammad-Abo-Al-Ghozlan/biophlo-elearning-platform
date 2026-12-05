<?php

namespace App\Http\Controllers;

use App\Http\Requests\NotificationTemplateRequest;
use App\Http\Resources\NotificationTemplateResource;
use App\Http\Resources\PaginatedResource;
use App\Models\NotificationTemplate;
use App\Services\NotificationTemplateText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NotificationTemplateController
{
    public function index(Request $request): JsonResponse
    {
        $templates = NotificationTemplate::query()->orderBy('event_key')->orderBy('channel')->orderBy('locale');

        return PaginatedResource::response($templates, $request, NotificationTemplateResource::class);
    }

    public function show(string $id): NotificationTemplateResource
    {
        return new NotificationTemplateResource(NotificationTemplate::query()->findOrFail($id));
    }

    public function store(NotificationTemplateRequest $request): JsonResponse
    {
        $fields = $request->validated();
        $fields['locale'] = strtolower($fields['locale']);
        $template = new NotificationTemplate($fields);
        $this->validateText($template);
        try {
            $template->save();
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A template already exists for this event, channel and locale.');
        }

        return (new NotificationTemplateResource($template->refresh()))->response()->setStatusCode(201);
    }

    public function update(NotificationTemplateRequest $request, string $id): NotificationTemplateResource
    {
        $template = DB::transaction(function () use ($request, $id): NotificationTemplate {
            $template = NotificationTemplate::query()->lockForUpdate()->findOrFail($id);
            abort_if($template->version !== (int) $request->validated('version'), 409, 'This template has changed. Reload it before saving.');
            $template->fill($request->safe()->except('version'));
            $this->validateText($template);
            if ($template->isDirty()) {
                $template->version++;
                $template->save();
            }

            return $template;
        });

        return new NotificationTemplateResource($template);
    }

    private function validateText(NotificationTemplate $template): void
    {
        $errors = [];
        foreach (['title_template' => $template->title_template, 'body_template' => $template->body_template] as $field => $text) {
            if (! NotificationTemplateText::isValid($text, $template->event_key)) {
                $errors[$field] = 'Use plain text and the placeholders allowed for this notification event.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
