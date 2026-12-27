<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Explicit boolean: read_at is null (unread) or a Carbon instance (read).
        $isRead = $this->read_at !== null;
        [$title, $body] = $this->localizedContent();

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $title,
            'body' => $body,
            'data' => $this->data,
            'action_url' => $this->action_url,
            'is_read' => $isRead,                                    // already bool
            'read_at' => $this->read_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function localizedContent(): array
    {
        $data = $this->data ?? [];

        if ($data === []) {
            return [$this->title, $this->body];
        }

        return match ($this->type) {
            'smart_match_found' => [
                __('notifications.match_title'),
                __('notifications.match_body', [
                    'kind' => __('notifications.report_types.'.($data['report_type'] ?? 'lost')),
                    'score' => $data['score'] ?? '',
                ]),
            ],
            'vaccination_reminder' => [
                __('notifications.vaccination_title', ['pet' => $data['pet_name'] ?? '']),
                __('notifications.vaccination_body', [
                    'pet' => $data['pet_name'] ?? '',
                    'vaccine' => $data['vaccine_name'] ?? '',
                    'date' => $data['due_date'] ?? '',
                ]),
            ],
            'medicine_reminder' => [
                __('notifications.medicine_title', ['pet' => $data['pet_name'] ?? '']),
                __('notifications.medicine_body', [
                    'pet' => $data['pet_name'] ?? '',
                    'medicine' => $data['medicine_name'] ?? '',
                    'time' => $data['scheduled_time'] ?? '',
                ]),
            ],
            'rental_request' => [
                __('notifications.rental_title', ['pet' => $data['pet_name'] ?? '']),
                __('notifications.rental_body', [
                    'requester' => $data['requester_name'] ?? '',
                    'pet' => $data['pet_name'] ?? '',
                    'start' => $data['start_date'] ?? '',
                    'end' => $data['end_date'] ?? '',
                ]),
            ],
            'business_approved' => [
                __('notifications.business_approved_title'),
                __('notifications.business_approved_body', ['business' => $data['business_name'] ?? '']),
            ],
            'business_rejected' => [
                __('notifications.business_rejected_title'),
                __('notifications.business_rejected_body', [
                    'business' => $data['business_name'] ?? '',
                    'reason' => $data['reason'] ?? '',
                ]),
            ],
            'service_approved' => [
                __('notifications.service_approved_title'),
                __('notifications.service_approved_body', ['service' => $data['service_name'] ?? '']),
            ],
            'service_rejected' => [
                __('notifications.service_rejected_title'),
                __('notifications.service_rejected_body', [
                    'service' => $data['service_name'] ?? '',
                    'reason' => $data['rejection_reason'] ?? '',
                ]),
            ],
            'service_removed' => [
                __('notifications.service_removed_title'),
                __('notifications.service_removed_body', ['service' => $data['service_name'] ?? '']),
            ],
            default => [$this->title, $this->body],
        };
    }
}
