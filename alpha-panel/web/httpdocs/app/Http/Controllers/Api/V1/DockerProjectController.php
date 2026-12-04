<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreDockerProjectRequest;
use App\Http\Requests\UpdateDockerProjectRequest;
use App\Models\DockerProject;
use App\Models\Domain;
use App\Services\DockerProjectManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read/create/update side of Docker Compose projects. Lifecycle actions (destroy, action,
 * logs, sync-status) and the project file manager are served by the web controllers,
 * which already speak JSON.
 */
class DockerProjectController extends ApiController
{
    public function index(): JsonResponse
    {
        $projects = DockerProject::with('createdBy:id,name,email')
            ->withCount('domainBindings')
            ->latest()
            ->get();

        return response()->json(['data' => $projects]);
    }

    public function show(DockerProject $dockerProject): JsonResponse
    {
        $dockerProject->load(['createdBy:id,name,email', 'domainBindings.domain:id,fqdn']);

        return response()->json(['data' => [
            ...$dockerProject->toArray(),
            'compose_yaml' => is_file($dockerProject->composeFilePath()) ? (string) file_get_contents($dockerProject->composeFilePath()) : null,
        ]]);
    }

    public function store(StoreDockerProjectRequest $request, DockerProjectManager $manager): JsonResponse
    {
        $project = $manager->create($request->validated(), $request->user()->id);

        return response()->json([
            'message' => __('Project created. Click Deploy to start it.'),
            'data' => $project->fresh(),
        ], 201);
    }

    public function update(UpdateDockerProjectRequest $request, DockerProject $dockerProject, DockerProjectManager $manager): JsonResponse
    {
        $manager->updateSettings($dockerProject, $request->validated(), $request->user()->id);

        return response()->json([
            'message' => __('Project settings saved.'),
            'data' => $dockerProject->fresh(),
        ]);
    }

    /**
     * Docker project bindings of a domain plus the projects that can still be bound.
     */
    public function domainBindings(Request $request, Domain $domain): JsonResponse
    {
        $this->authorize('update', $domain);

        return response()->json([
            'data' => $domain->dockerProjectBindings()->with('dockerProject')->get(),
            'available_projects' => DockerProject::query()
                ->bindableBy($request->user())
                ->whereIn('status', ['running', 'stopped', 'failed'])
                ->get(['id', 'name', 'display_name', 'status']),
        ]);
    }
}
