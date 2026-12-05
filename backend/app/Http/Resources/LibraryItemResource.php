<?php

namespace App\Http\Resources;

use App\Enums\LibraryKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

final class LibraryItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $item = $this->resource;
        $library = LibraryKind::from($item->library);
        $admin = $request->routeIs('admin.library.*');
        $data = [
            'id' => $item->id, 'slug' => $item->slug, 'title' => $item->title, 'summary' => $item->summary,
            'published_at' => $item->published_at === null ? null : Carbon::parse($item->published_at)->toISOString(),
        ];
        foreach (array_keys($library->taxonomies()) as $field) {
            $data[$field] = $item->{$field};
        }

        $files = [];
        foreach ($library->files() as $kind => [$id, $label]) {
            if ($item->{$id} !== null && $item->{$label} !== null) {
                $files[] = [
                    'kind' => $kind, 'label' => $item->{$label}, 'mime_type' => 'application/pdf',
                    'download_path' => route('library.download', ['library' => $library->value, 'id' => $item->id, 'kind' => $kind], absolute: false),
                ];
            }
            if ($admin) {
                $data += [$id => $item->{$id}, $label => $item->{$label}];
            }
        }

        if ($library === LibraryKind::Resource) {
            $data += ['type' => $item->type, 'file' => $files[0] ?? null];
            if (! $request->routeIs('library.index', 'admin.library.index')) {
                $data += ['body' => $item->body, 'author' => $item->author, 'license' => $item->license];
            }
            if ($admin) {
                $data['course_id'] = $item->course_id;
            }
        } else {
            $data += [
                'year' => $item->year, 'session' => $item->session, 'paper_code' => $item->paper_code,
                'marks' => $item->marks, 'available_files' => $files,
            ];
        }
        if ($admin) {
            $data += ['status' => $item->status, 'visibility' => $item->visibility];
        }

        return $data;
    }
}
