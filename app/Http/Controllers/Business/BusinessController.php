<?php

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessDocument;
use App\Models\BusinessType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class BusinessController extends Controller
{
    /**
     * List user's businesses and approved public businesses.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Own businesses
        $myBusinesses = Business::with(['businessType', 'documents'])
            ->where('user_id', $user->id)
            ->latest()
            ->get();

        // Approved public businesses
        $publicBusinesses = Business::with('businessType')
            ->approved()
            ->latest()
            ->limit(20)
            ->get();

        return response()->json([
            'my_businesses' => $myBusinesses,
            'public_businesses' => $publicBusinesses,
        ]);
    }

    /**
     * Submit a new business verification application.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'business_type_id' => 'required|exists:business_types,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'district' => 'nullable|string|max:100',

            'phone' => [
                'required',
                'string',
                'max:20',
                'regex:/\A(?:0[1-9][0-9]{8}|\+94[1-9][0-9]{8})\z/',
            ],

            'email' => 'required|email|max:255',
            'website' => 'nullable|url|max:255',

            // Documents
            'documents' => 'required|array|min:1|max:5',
            'documents.*.type' => 'required|string|max:100',
            'documents.*.file' =>
                'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);

        // Ensure the business type is active.
        $type = BusinessType::where('id', $validated['business_type_id'])
            ->where('is_active', true)
            ->firstOrFail();

        DB::beginTransaction();

        try {
            // Lock the user record before checking duplicate applications.
            User::query()
                ->lockForUpdate()
                ->findOrFail($request->user()->id);

            // Prevent duplicate pending or approved applications.
            $existing = Business::where('user_id', $request->user()->id)
                ->where('business_type_id', $type->id)
                ->whereIn('status', ['pending', 'approved'])
                ->exists();

            if ($existing) {
                DB::rollBack();

                return response()->json([
                    'message' => 'You already have a pending or approved application for this business type.',
                ], 422);
            }

            // Create business.
            $business = Business::create([
                'user_id' => $request->user()->id,
                'business_type_id' => $type->id,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'address' => $validated['address'] ?? null,
                'city' => $validated['city'] ?? null,
                'district' => $validated['district'] ?? null,
                'phone' => $validated['phone'],
                'email' => $validated['email'],
                'website' => $validated['website'] ?? null,
                'status' => 'pending',
                'submitted_at' => now(),
            ]);

            // Store documents in private storage.
            foreach ($validated['documents'] as $doc) {
                $file = $doc['file'];

                $path = $file->store(
                    "business_documents/{$business->id}",
                    'local'
                );

                BusinessDocument::create([
                    'business_id' => $business->id,
                    'document_type' => $doc['type'],
                    'file_path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Business application submitted successfully. Awaiting admin approval.',
                'business' => $business->load(
                    'businessType',
                    'documents'
                ),
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to submit application.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Show a business.
     * Owners and authorized administrators can view documents.
     * Other users can only view approved businesses.
     */
    public function show(Request $request, Business $business)
    {
        $user = $request->user();

        $isOwner = $user
            && (int) $business->user_id === (int) $user->id;

        $isAdmin = $user
            && $user->isAdmin()
            && $user->is_active
            && $user->email_verified_at !== null;

        $isApproved = $business->isApproved();

        if (!$isOwner && !$isAdmin && !$isApproved) {
            return response()->json([
                'message' => 'Not found.',
            ], 404);
        }

        $business->load(
            'businessType',
            'user:id,name,email'
        );

        if ($isOwner || $isAdmin) {
            $business->load('documents');
        } else {
            $business->unsetRelation('documents');
        }

        return response()->json([
            'data' => $business,
        ]);
    }

    /**
     * Update a pending or rejected business.
     * Rejected businesses require explicit resubmission.
     */
    public function update(Request $request, Business $business)
    {
        // Ensure owner.
        if ($business->user_id !== $request->user()->id) {
            return response()->json([
                'message' => 'Unauthorized.',
            ], 403);
        }

        if ($business->isApproved()) {
            return response()->json([
                'message' => 'Approved businesses cannot be edited here. Contact admin.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'district' => 'nullable|string|max:100',

            'phone' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                'regex:/\A(?:0[1-9][0-9]{8}|\+94[1-9][0-9]{8})\z/',
            ],

            'email' => 'sometimes|required|email|max:255',
            'website' => 'nullable|url|max:255',
        ]);

        $business->update($validated);

        return response()->json([
            'message' => 'Business updated.',
            'business' => $business->fresh(
                'businessType',
                'documents'
            ),
        ]);
    }

    /**
     * Resubmit a rejected business verification application.
     */
    public function resubmit(Request $request, Business $business)
    {
        $user = $request->user();

        // Only the active, verified business owner may resubmit.
        abort_unless(
            $user
            && $user->is_active
            && $user->email_verified_at !== null
            && (int) $business->user_id === (int) $user->id,
            403
        );

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'district' => 'nullable|string|max:100',

            'phone' => [
                'required',
                'string',
                'max:20',
                'regex:/\A(?:0[1-9][0-9]{8}|\+94[1-9][0-9]{8})\z/',
            ],

            'email' => 'required|email|max:255',
            'website' => 'nullable|url|max:255',

            // Replacement verification documents.
            'documents' => 'required|array|min:1|max:5',
            'documents.*.type' => 'required|string|max:100',
            'documents.*.file' =>
                'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);

        $disk = Storage::disk('local');

        $newPaths = [];
        $oldPaths = [];

        try {
            $updatedBusiness = DB::transaction(function () use (
                $business,
                $user,
                $validated,
                &$newPaths,
                &$oldPaths
            ) {
                // Serialize creation and resubmission operations
                // belonging to the same user.
                $lockedUser = User::query()
                    ->lockForUpdate()
                    ->findOrFail($user->id);

                abort_unless(
                    $lockedUser->is_active
                    && $lockedUser->email_verified_at !== null,
                    403
                );

                // Lock the business and recheck the current state.
                $locked = Business::query()
                    ->lockForUpdate()
                    ->findOrFail($business->id);

                abort_unless(
                    (int) $locked->user_id === (int) $user->id,
                    403
                );

                // Only rejected businesses can be resubmitted.
                abort_unless(
                    $locked->isRejected(),
                    409,
                    'Only rejected businesses can be resubmitted.'
                );

                // Ensure the existing business type is active.
                abort_unless(
                    $locked->businessType()
                        ->where('is_active', true)
                        ->exists(),
                    422,
                    'This business type is no longer active.'
                );

                // Prevent duplicate pending or approved businesses
                // for the same owner and business type.
                $duplicate = Business::query()
                    ->where('user_id', $user->id)
                    ->where(
                        'business_type_id',
                        $locked->business_type_id
                    )
                    ->where('id', '!=', $locked->id)
                    ->whereIn('status', ['pending', 'approved'])
                    ->exists();

                abort_if(
                    $duplicate,
                    422,
                    'You already have a pending or approved application for this business type.'
                );

                // Preserve existing file paths for later cleanup.
                $oldPaths = $locked->documents()
                    ->pluck('file_path')
                    ->all();

                $newDocuments = [];

                // Store replacement files in a unique private directory.
                $directory = "business_documents/{$locked->id}/"
                    . \Illuminate\Support\Str::uuid();

                // Upload all replacement documents.
                foreach ($validated['documents'] as $doc) {
                    $file = $doc['file'];

                    $path = $file->store(
                        $directory,
                        'local'
                    );

                    if (!$path) {
                        throw new \RuntimeException(
                            'Failed to store verification document.'
                        );
                    }

                    $newPaths[] = $path;

                    $newDocuments[] = [
                        'document_type' => $doc['type'],
                        'file_path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                    ];
                }

                // Replace document database records.
                $locked->documents()->delete();

                $locked->documents()->createMany($newDocuments);

                // Separate business details from uploaded files.
                $details = $validated;

                unset($details['documents']);

                // Reset the application to pending review.
                $locked->update(array_merge($details, [
                    'status' => 'pending',
                    'rejection_reason' => null,
                    'submitted_at' => now(),
                    'approved_at' => null,
                    'approved_by' => null,
                ]));

                return $locked;
            });

        } catch (\Throwable $e) {
            // Remove newly uploaded files if the transaction fails.
            if (!empty($newPaths)) {
                try {
                    if (!$disk->delete($newPaths)) {
                        report(new \RuntimeException(
                            'Failed to clean up new business documents.'
                        ));
                    }
                } catch (\Throwable $cleanupError) {
                    report($cleanupError);
                }
            }

            throw $e;
        }

        // Remove replaced documents only after the transaction succeeds.
        foreach ($oldPaths as $path) {
            try {
                // Do not delete files still referenced by another record.
                if (
                    !BusinessDocument::where(
                        'file_path',
                        $path
                    )->exists()
                ) {
                    if (!$disk->delete($path)) {
                        report(new \RuntimeException(
                            'Failed to remove an old business document.'
                        ));
                    }
                }
            } catch (\Throwable $cleanupError) {
                report($cleanupError);
            }
        }

        return response()->json([
            'message' => 'Business application resubmitted successfully. Awaiting admin approval.',
            'business' => $updatedBusiness->fresh(
                'businessType',
                'documents'
            ),
        ]);
    }

    /**
     * Delete own business.
     */
    public function destroy(Request $request, Business $business)
    {
        if ($business->user_id !== $request->user()->id) {
            return response()->json([
                'message' => 'Unauthorized.',
            ], 403);
        }

        // Delete documents from private storage.
        foreach ($business->documents as $doc) {
            Storage::disk('local')->delete($doc->file_path);
        }

        $business->delete();

        return response()->json([
            'message' => 'Business deleted.',
        ]);
    }

    /**
     * Securely download a private business verification document.
     */
    public function downloadDocument(
        Request $request,
        Business $business,
        BusinessDocument $document
    ) {
        $user = $request->user();

        $isOwner = $user
            && (int) $business->user_id === (int) $user->id;

        $isAdmin = $user
            && $user->isAdmin();

        $isVerifiedUser = $user
            && $user->is_active
            && $user->email_verified_at !== null;

        // Only authorized and verified users may download documents.
        if (!$isVerifiedUser || (!$isOwner && !$isAdmin)) {
            abort(404);
        }

        // Ensure the document belongs to the requested business.
        if ((int) $document->business_id !== (int) $business->id) {
            abort(404);
        }

        $disk = Storage::disk('local');

        // Ensure the private file exists.
        if (!$disk->exists($document->file_path)) {
            abort(404);
        }

        return $disk->download(
            $document->file_path,
            $document->original_name,
            [
                'Content-Type' => 'application/octet-stream',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }
}
