import {
    MySupportTicketsIndex,
    type SupportTicketRow,
} from '@/components/support/my-support-tickets-index';

type Props = {
    tickets: {
        data: SupportTicketRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    links: { create: string; index: string };
};

export default function OwnerSupportTicketsIndex({ tickets, links }: Props) {
    return (
        <MySupportTicketsIndex
            title="My Support Tickets"
            tickets={tickets.data}
            createUrl={links.create}
            listUrl={links.index}
            listMeta={tickets.meta}
        />
    );
}
