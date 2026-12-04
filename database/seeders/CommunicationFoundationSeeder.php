<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Communications\CommunicationEventCatalog;
use App\Models\CommunicationEvent;
use App\Models\CommunicationTemplate;
use Illuminate\Database\Seeder;

class CommunicationFoundationSeeder extends Seeder
{
    public function run(): void
    {
        foreach (CommunicationEventCatalog::definitions() as $event) {
            CommunicationEvent::query()->updateOrCreate(
                ['code' => $event['code']],
                [
                    'name' => $event['name'],
                    'category' => $event['category'],
                    'mandatory' => $event['mandatory'],
                    'is_active' => true,
                ],
            );
        }

        $templates = [
            [
                'event_code' => 'user.membership.deactivated',
                'channel' => 'in_app',
                'language' => 'en',
                'name' => 'In-app membership deactivated',
                'subject' => null,
                'body' => 'Your access to {{company_name}} has been deactivated.',
                'variables' => ['company_name'],
            ],
            [
                'event_code' => 'document.manual_share',
                'channel' => 'email',
                'language' => 'en',
                'name' => 'Email document share (English)',
                'subject' => '{{document_label}} from {{company_name}}',
                'body' => "Hello {{recipient_name}},\n\n{{message_preview}}\n\n— {{company_name}}",
                'variables' => ['document_label', 'company_name', 'message_preview', 'recipient_name'],
            ],
            [
                'event_code' => 'document.manual_share',
                'channel' => 'email',
                'language' => 'hi',
                'name' => 'Email document share (Hindi)',
                'subject' => '{{company_name}} से दस्तावेज़ {{document_label}}',
                'body' => "नमस्ते {{recipient_name}},\n\n{{message_preview}}\n\n— {{company_name}}",
                'variables' => ['document_label', 'company_name', 'message_preview', 'recipient_name'],
            ],
            [
                'event_code' => 'document.manual_share',
                'channel' => 'sms',
                'language' => 'en',
                'name' => 'SMS document share',
                'subject' => null,
                'body' => '{{company_name}}: {{document_label}} — {{short_link}}',
                'variables' => ['company_name', 'document_label', 'short_link'],
            ],
            [
                'event_code' => 'document.manual_share',
                'channel' => 'whatsapp',
                'language' => 'en',
                'name' => 'WhatsApp document share (English)',
                'subject' => null,
                'body' => '{{company_name}}: Please find {{document_label}}. {{message_preview}}',
                'variables' => ['company_name', 'document_label', 'message_preview'],
            ],
            [
                'event_code' => 'document.manual_share',
                'channel' => 'whatsapp',
                'language' => 'hi',
                'name' => 'WhatsApp document share (Hindi)',
                'subject' => null,
                'body' => '{{company_name}}: कृपया दस्तावेज़ {{document_label}} देखें। {{message_preview}}',
                'variables' => ['company_name', 'document_label', 'message_preview'],
            ],
            [
                'event_code' => 'broker.invoice.issued',
                'channel' => 'email',
                'language' => 'en',
                'name' => 'Broker Tax Invoice Issued',
                'subject' => 'Invoice {{invoice_number}} from {{company_name}}',
                'body' => "Dear {{customer_name}},\n\nTax Invoice {{invoice_number}} for {{amount}} has been issued.\n\n— {{company_name}}",
                'variables' => ['company_name', 'invoice_number', 'customer_name', 'amount'],
            ],
            [
                'event_code' => 'bilty.created',
                'channel' => 'whatsapp',
                'language' => 'en',
                'name' => 'Bilty Consignment Created',
                'subject' => null,
                'body' => '{{company_name}}: Bilty {{lr_number}} ({{route}}) created for {{customer_name}}.',
                'variables' => ['company_name', 'lr_number', 'route', 'customer_name'],
            ],
        ];

        foreach ($templates as $template) {
            CommunicationTemplate::query()->updateOrCreate(
                [
                    'event_code' => $template['event_code'],
                    'channel' => $template['channel'],
                    'name' => $template['name'],
                ],
                [
                    'language' => $template['language'],
                    'subject' => $template['subject'],
                    'body' => $template['body'],
                    'variables' => $template['variables'],
                    'approval_status' => 'approved',
                    'version' => 1,
                    'is_active' => true,
                ],
            );
        }
    }
}
