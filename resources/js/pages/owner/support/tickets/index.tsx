import {
    MySupportTicketsIndex,
    type SupportTicketRow,
} from '@/components/support/my-support-tickets-index';

type Props = {
    tickets: {
        data: SupportTicketRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    links: { create: string };
};

export default function OwnerSupportTicketsIndex({ tickets, links }: Props) {
    return (
        <MySupportTicketsIndex
            title="My Support Tickets"
            description="Raise and follow support requests for your workspace."
            tickets={tickets.data}
            createUrl={links.create}
        />
    );
}
