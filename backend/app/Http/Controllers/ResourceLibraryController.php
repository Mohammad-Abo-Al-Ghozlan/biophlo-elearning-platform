<?php

namespace App\Http\Controllers;

use App\Enums\LibraryKind;
use App\Http\Requests\LibraryWriteRequest;
use App\Http\Resources\LibraryItemResource;
use App\Http\Resources\PaginatedResource;
use App\Models\User;
use App\Services\MediaVault;
use App\Services\ResourceLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ResourceLibraryController
{
    public function __construct(private readonly ResourceLibrary $catalog, private readonly MediaVault $vault) {}

    public function index(Request $request, LibraryKind $library): JsonResponse
    {
        return $this->list($request, $library, public: true);
    }

    public function adminIndex(Request $request, LibraryKind $library): JsonResponse
    {
        return $this->list($request, $library, public: false);
    }

    public function show(LibraryKind $library, string $slug): LibraryItemResource
    {
        return new LibraryItemResource($this->catalog->query($library, public: true)->where('slug', $slug)->firstOrFail());
    }

    public function adminShow(LibraryKind $library, string $id): LibraryItemResource
    {
        return new LibraryItemResource($this->catalog->query($library)->where('id', $id)->firstOrFail());
    }

    public function store(LibraryWriteRequest $request, LibraryKind $library): JsonResponse
    {
        $item = $this->catalog->save($library, $this->actor($request), $request->validated());

        return (new LibraryItemResource($item))->response()->setStatusCode(201);
    }

    public function update(LibraryWriteRequest $request, LibraryKind $library, string $id): LibraryItemResource
    {
        return new LibraryItemResource($this->catalog->save($library, $this->actor($request), $request->validated(), $id));
    }

    public function publish(Request $request, LibraryKind $library, string $id): LibraryItemResource
    {
        $data = $request->validate(['action' => ['sometimes', 'required', 'in:publish,draft,archived']]);

        return new LibraryItemResource($this->catalog->transition($library, $this->actor($request), $id, $data['action'] ?? 'publish'));
    }

    public function destroy(LibraryKind $library, string $id): Response
    {
        $this->catalog->delete($library, $id);

        return response()->noContent();
    }

    public function download(Request $request, LibraryKind $library, string $id): JsonResponse
    {
        $data = Validator::make($request->query(), ['kind' => ['sometimes', 'required', Rule::in(array_keys($library->files()))]])->validate();
        $kind = $data['kind'] ?? array_key_first($library->files());
        $user = $request->user('web');
        $viewer = $user instanceof User ? $user : null;
        $download = $this->catalog->download($library, $id, $kind, $viewer);
        $parameters = [
            'library' => $library->value, 'id' => $id, 'kind' => $kind,
            'media' => $download['file']->id, 'revision' => $download['revision'],
        ];
        if (! $download['public']) {
            abort_if($viewer === null, 404);
            $parameters['viewer'] = $viewer->id;
        }
        $expires = now()->addMinutes(5);
        $url = URL::temporarySignedRoute('library.file', $expires, $parameters, absolute: false);

        return response()->json(['data' => [
            'url' => rtrim(Config::string('app.url'), '/').$url, 'expires_at' => $expires->toISOString(),
            'file_name' => $download['file']->filename, 'label' => $download['label'], 'mime_type' => $download['file']->mime_type,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function file(Request $request, LibraryKind $library, string $id): StreamedResponse
    {
        $user = $request->user('web');
        $viewer = $user instanceof User ? $user : null;
        $kind = $request->query('kind');
        $signedViewer = $request->query('viewer');
        abort_unless(is_string($kind), 404);
        abort_if($signedViewer !== null && ($viewer === null || $signedViewer !== $viewer->id), 404);
        $download = $this->catalog->download($library, $id, $kind, $viewer);
        abort_if((! $download['public'] && $signedViewer === null)
            || $request->query('media') !== $download['file']->id
            || $request->query('revision') !== $download['revision'], 404);

        return $this->vault->downloadFile($download['file']);
    }

    private function list(Request $request, LibraryKind $library, bool $public): JsonResponse
    {
        $rules = PaginatedResource::rules() + ['q' => ['nullable', 'string', 'max:120', 'regex:/\A[^\x00]*\z/u']];
        $taxonomies = array_keys($library->taxonomies());
        foreach ($taxonomies as $field) {
            $rules[$field === 'exam_board_id' ? 'board_id' : $field] = ['sometimes', 'required', 'uuid'];
        }
        $direct = $library === LibraryKind::Resource ? [
            'type' => ['sometimes', 'required', 'in:'.implode(',', LibraryKind::RESOURCE_TYPES)],
        ] : [
            'year' => ['sometimes', 'required', 'integer', 'between:1900,2100'],
            'session' => ['sometimes', 'required', 'string', 'max:40', 'not_regex:/\x00/'],
        ];
        if (! $public) {
            $direct += [
                'status' => ['sometimes', 'required', 'in:draft,published,archived'],
                'visibility' => ['sometimes', 'required', 'in:public,private,unlisted'],
            ];
        }
        $filters = Validator::make($request->query(), $rules + $direct)->validate();
        $query = $this->catalog->query($library, $public);
        foreach ([...$taxonomies, ...array_keys($direct)] as $field) {
            $parameter = $field === 'exam_board_id' ? 'board_id' : $field;
            if (isset($filters[$parameter])) {
                $query->where($field, $filters[$parameter]);
            }
        }
        if (isset($filters['q'])) {
            $search = $library === LibraryKind::Resource ? "concat_ws(' ', title, summary)" : "concat_ws(' ', title, summary, paper_code, session)";
            $query->whereRaw("strpos(lower({$search}), lower(?)) > 0", [$filters['q']]);
        }
        $query->orderByDesc($public ? ($library === LibraryKind::Paper ? 'year' : 'published_at') : 'updated_at')->orderBy('id');

        return PaginatedResource::fromQuery($query, $filters, LibraryItemResource::class);
    }

    private function actor(Request $request): User
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
