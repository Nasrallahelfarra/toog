<?php

namespace App\Services\Design;

use App\Jobs\GenerateDesigns;
use App\Models\Design;
use App\Models\DesignRequest;
use App\Models\DesignRequestImage;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Starts an edit of an existing design: a new request that works from a
 * copy of the design's image, so deleting the original later cannot break
 * the edit. Used by the studio's edit form and by the design assistant.
 */
class DesignEdits
{
    /**
     * @param  list<string>  $lines  the edit lines, in the order to apply them
     * @param  array{output_type?: string|null, aspect_ratio?: string|null, variants_count?: int|null, studio_conversation_id?: int|null}  $options
     * @return DesignRequest|null null when the design's image is gone
     */
    public function start(Store $store, User $user, Design $design, array $lines, array $options = []): ?DesignRequest
    {
        $disk = Storage::disk('public');
        if (! $design->image_path || ! $disk->exists($design->image_path)) {
            return null;
        }

        $source = "design-sources/{$store->id}/".Str::uuid().'.'.(pathinfo($design->image_path, PATHINFO_EXTENSION) ?: 'png');
        $disk->copy($design->image_path, $source);

        $parentRequest = $design->request;
        $request = DesignRequest::query()->create([
            'store_id' => $store->id,
            'user_id' => $user->id,
            'evaluation_id' => $design->evaluation_id ?? $parentRequest?->evaluation_id,
            'parent_design_id' => $design->id,
            'type' => DesignRequest::REFINEMENT,
            'title' => $design->title,
            'prompt' => implode("\n", $lines),
            'category' => $parentRequest?->category,
            'output_type' => ($options['output_type'] ?? null) ?: $design->output_type,
            'aspect_ratio' => ($options['aspect_ratio'] ?? null) ?: $design->aspect_ratio,
            'variants_count' => ($options['variants_count'] ?? null) ?: 1,
            'source_image_path' => $source,
            'studio_conversation_id' => $options['studio_conversation_id'] ?? null,
            'status' => 'pending',
        ]);

        // The merchant's own fabric and detail photos follow every edit of a
        // look (and edits of edits), so the fabric stays faithful.
        foreach (($parentRequest?->images ?? collect())->whereIn('role', ['fabric', 'detail'])->values() as $position => $image) {
            DesignRequestImage::query()->create([
                'store_id' => $store->id,
                'user_id' => $user->id,
                'design_request_id' => $request->id,
                'role' => $image->role,
                'position' => $position,
                'path' => $image->path,
                'width' => $image->width,
                'height' => $image->height,
            ]);
        }

        GenerateDesigns::dispatch($request->id);

        return $request;
    }
}
