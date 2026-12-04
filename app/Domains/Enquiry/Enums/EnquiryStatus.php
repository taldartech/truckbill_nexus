<?php

namespace App\Domains\Enquiry\Enums;

enum EnquiryStatus: string
{
    case New = 'new';
    case UnderReview = 'under_review';
    case QuotationRequested = 'quotation_requested';
    case QuotationsReceived = 'quotations_received';
    case Selected = 'selected';
    case BookingDetailsPending = 'booking_details_pending';
    case Converted = 'converted';
    case OnHold = 'on_hold';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::UnderReview => 'Under Review',
            self::QuotationRequested => 'Quotation Requested',
            self::QuotationsReceived => 'Quotations Received',
            self::Selected => 'Transporter Finalized',
            self::BookingDetailsPending => 'Booking Details Pending',
            self::Converted => 'Converted',
            self::OnHold => 'On Hold',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isClosed(): bool
    {
        return in_array($this, [
            self::Converted,
            self::Rejected,
            self::Cancelled,
        ], true);
    }

    public function isMutable(): bool
    {
        return ! $this->isClosed();
    }

    /**
     * @return list<self>
     */
    public static function customerLifecycle(): array
    {
        return [
            self::New,
            self::QuotationRequested,
            self::QuotationsReceived,
            self::Selected,
            self::BookingDetailsPending,
            self::Converted,
        ];
    }
}
