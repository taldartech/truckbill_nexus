export type DashboardModules = {
    broker: {
        bilties: number;
        pending_lorry_hires: number;
        pending_pod: number;
        pending_invoices: number | null;
    } | null;
    ownfleet: {
        trips: number;
        running_trips: number;
        completed_trips: number;
        available_vehicles: number;
    } | null;
    partload: {
        bilties: number;
        in_transit: number;
        pending_loading: number;
        pending_deliveries: number;
    } | null;
};

export function DashboardModuleSummaries({
    modules,
}: {
    modules: DashboardModules;
}) {
    const blocks = [
        modules.broker
            ? {
                  title: 'Broker',
                  rows: [
                      ['Total Bilties', modules.broker.bilties],
                      [
                          'Pending Lorry Hire',
                          modules.broker.pending_lorry_hires,
                      ],
                      ['Pending POD', modules.broker.pending_pod],
                      ['Pending Invoices', modules.broker.pending_invoices],
                  ],
              }
            : null,
        modules.ownfleet
            ? {
                  title: 'OwnFleet',
                  rows: [
                      ['Total Trips', modules.ownfleet.trips],
                      ['Running Trips', modules.ownfleet.running_trips],
                      ['Completed Trips', modules.ownfleet.completed_trips],
                      [
                          'Available Vehicles',
                          modules.ownfleet.available_vehicles,
                      ],
                  ],
              }
            : null,
        modules.partload
            ? {
                  title: 'Partload',
                  rows: [
                      ['Total Bilties', modules.partload.bilties],
                      ['In Transit', modules.partload.in_transit],
                      ['Pending Loading', modules.partload.pending_loading],
                      [
                          'Pending Deliveries',
                          modules.partload.pending_deliveries,
                      ],
                  ],
              }
            : null,
    ].filter((block) => block !== null);

    if (blocks.length === 0) {
        return null;
    }

    return (
        <section
            aria-label="Module summary"
            className="grid gap-2 md:grid-cols-2 xl:grid-cols-3"
        >
            {blocks.map((block) => (
                <div
                    key={block.title}
                    className="rounded-lg border border-border bg-card p-3"
                >
                    <h2 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        {block.title}
                    </h2>
                    <dl className="space-y-1">
                        {block.rows.map(([label, value]) =>
                            value == null ? null : (
                                <div
                                    key={label}
                                    className="flex items-center justify-between gap-3 text-sm"
                                >
                                    <dt className="text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="font-medium tabular-nums">
                                        {value}
                                    </dd>
                                </div>
                            ),
                        )}
                    </dl>
                </div>
            ))}
        </section>
    );
}
