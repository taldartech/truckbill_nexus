import { MetricCard } from '@/components/ui/metric-card';
import {
    formatAmount,
    formatPercent,
    formatWeightKg,
    formatWeightMt,
} from '@/lib/display-format';

export type DashboardModules = {
    broker: {
        bilties: number;
        lorry_hires: number;
        booked_freight: string | null;
        lorry_hire_expenses: string | null;
        gross_profitability: string | null;
        profit_margin: string | null;
        pending_lorry_hires: number;
        pending_pod: number;
        pending_invoices: number | null;
        transporter_outstanding: string | null;
    } | null;
    ownfleet: {
        owned_vehicles: number;
        available_vehicles: number;
        vehicles_on_trip: number;
        maintenance_vehicles: number;
        completed_trips: number;
        distance_km: string;
        goods_transported_mt: string;
        freight_revenue: string | null;
        trip_expenses: string | null;
        trip_profitability: string | null;
        revenue_per_km: string | null;
        cost_per_km: string | null;
        fuel_efficiency: string | null;
        fleet_utilization: string | null;
    } | null;
    partload: {
        bilties: number;
        packages: number;
        weight_kg: string;
        freight: string | null;
        outgoing_challans: number;
        pending_loading: number;
        in_transit: number;
        pending_forwarding: number;
        pending_deliveries: number;
        completed_deliveries: number;
        freight_collections: string | null;
        operating_expenses: string | null;
        profitability: string | null;
    } | null;
};

function money(value: string | null | undefined): string {
    return value == null ? '—' : formatAmount(value);
}

function profitTone(
    value: string | null | undefined,
): 'green' | 'red' | 'neutral' {
    if (value == null) {
        return 'neutral';
    }

    return Number.parseFloat(value) < 0 ? 'red' : 'green';
}

export function DashboardModuleSummaries({
    modules,
    showMoney,
}: {
    modules: DashboardModules;
    showMoney: boolean;
}) {
    return (
        <div className="space-y-4">
            {modules.broker ? (
                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">Broker</h2>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <MetricCard
                            label="Total bilties"
                            value={modules.broker.bilties}
                        />
                        <MetricCard
                            label="Total lorry hires"
                            value={modules.broker.lorry_hires}
                        />
                        {showMoney ? (
                            <>
                                <MetricCard
                                    label="Booked freight"
                                    value={money(modules.broker.booked_freight)}
                                    tone="green"
                                />
                                <MetricCard
                                    label="Lorry hire expenses"
                                    value={money(
                                        modules.broker.lorry_hire_expenses,
                                    )}
                                    tone="amber"
                                />
                                <MetricCard
                                    label="Gross profitability"
                                    value={money(
                                        modules.broker.gross_profitability,
                                    )}
                                    tone={profitTone(
                                        modules.broker.gross_profitability,
                                    )}
                                />
                                <MetricCard
                                    label="Profit margin"
                                    value={
                                        modules.broker.profit_margin == null
                                            ? '—'
                                            : formatPercent(
                                                  modules.broker.profit_margin,
                                              )
                                    }
                                    tone={profitTone(
                                        modules.broker.gross_profitability,
                                    )}
                                />
                            </>
                        ) : null}
                        <MetricCard
                            label="Pending lorry hires"
                            value={modules.broker.pending_lorry_hires}
                            tone="amber"
                        />
                        <MetricCard
                            label="Pending POD"
                            value={modules.broker.pending_pod}
                            tone="amber"
                        />
                        {modules.broker.pending_invoices != null ? (
                            <MetricCard
                                label="Pending invoices"
                                value={modules.broker.pending_invoices}
                                tone="amber"
                            />
                        ) : null}
                        {showMoney ? (
                            <MetricCard
                                label="Transporter outstanding"
                                value={money(
                                    modules.broker.transporter_outstanding,
                                )}
                                tone="amber"
                            />
                        ) : null}
                    </div>
                </section>
            ) : null}

            {modules.ownfleet ? (
                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">OwnFleet</h2>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <MetricCard
                            label="Owned vehicles"
                            value={modules.ownfleet.owned_vehicles}
                        />
                        <MetricCard
                            label="Available vehicles"
                            value={modules.ownfleet.available_vehicles}
                            tone="green"
                        />
                        <MetricCard
                            label="Vehicles on trip"
                            value={modules.ownfleet.vehicles_on_trip}
                            tone="blue"
                        />
                        <MetricCard
                            label="Under maintenance"
                            value={modules.ownfleet.maintenance_vehicles}
                            tone="amber"
                        />
                        <MetricCard
                            label="Completed trips"
                            value={modules.ownfleet.completed_trips}
                        />
                        <MetricCard
                            label="Distance travelled"
                            value={`${modules.ownfleet.distance_km} KM`}
                        />
                        <MetricCard
                            label="Goods transported"
                            value={formatWeightMt(
                                modules.ownfleet.goods_transported_mt,
                            )}
                        />
                        {showMoney ? (
                            <>
                                <MetricCard
                                    label="Freight revenue"
                                    value={money(
                                        modules.ownfleet.freight_revenue,
                                    )}
                                    tone="green"
                                />
                                <MetricCard
                                    label="Trip expenses"
                                    value={money(
                                        modules.ownfleet.trip_expenses,
                                    )}
                                    tone="amber"
                                />
                                <MetricCard
                                    label="Trip profitability"
                                    value={money(
                                        modules.ownfleet.trip_profitability,
                                    )}
                                    tone={profitTone(
                                        modules.ownfleet.trip_profitability,
                                    )}
                                />
                                <MetricCard
                                    label="Average revenue per KM"
                                    value={money(
                                        modules.ownfleet.revenue_per_km,
                                    )}
                                />
                                <MetricCard
                                    label="Average cost per KM"
                                    value={money(modules.ownfleet.cost_per_km)}
                                />
                            </>
                        ) : null}
                        <MetricCard
                            label="Average fuel efficiency"
                            value={
                                modules.ownfleet.fuel_efficiency == null
                                    ? '—'
                                    : `${modules.ownfleet.fuel_efficiency} KM/L`
                            }
                        />
                        <MetricCard
                            label="Fleet utilization"
                            value={
                                modules.ownfleet.fleet_utilization == null
                                    ? '—'
                                    : formatPercent(
                                          modules.ownfleet.fleet_utilization,
                                      )
                            }
                        />
                    </div>
                </section>
            ) : null}

            {modules.partload ? (
                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">Partload</h2>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <MetricCard
                            label="Total bilties"
                            value={modules.partload.bilties}
                        />
                        <MetricCard
                            label="Total packages"
                            value={modules.partload.packages}
                        />
                        <MetricCard
                            label="Total weight"
                            value={formatWeightKg(modules.partload.weight_kg)}
                        />
                        {showMoney ? (
                            <MetricCard
                                label="Total freight"
                                value={money(modules.partload.freight)}
                                tone="green"
                            />
                        ) : null}
                        <MetricCard
                            label="Outgoing challans"
                            value={modules.partload.outgoing_challans}
                        />
                        <MetricCard
                            label="Pending loading"
                            value={modules.partload.pending_loading}
                            tone="amber"
                        />
                        <MetricCard
                            label="In-transit consignments"
                            value={modules.partload.in_transit}
                            tone="blue"
                        />
                        <MetricCard
                            label="Pending forwarding"
                            value={modules.partload.pending_forwarding}
                            tone="amber"
                        />
                        <MetricCard
                            label="Pending deliveries"
                            value={modules.partload.pending_deliveries}
                            tone="amber"
                        />
                        <MetricCard
                            label="Completed deliveries"
                            value={modules.partload.completed_deliveries}
                            tone="green"
                        />
                        {showMoney ? (
                            <>
                                <MetricCard
                                    label="Freight collections"
                                    value={money(
                                        modules.partload.freight_collections,
                                    )}
                                    tone="green"
                                />
                                <MetricCard
                                    label="Recorded operational expenses"
                                    value={money(
                                        modules.partload.operating_expenses,
                                    )}
                                    tone="amber"
                                />
                                {modules.partload.profitability != null ? (
                                    <MetricCard
                                        label="Profitability"
                                        value={money(
                                            modules.partload.profitability,
                                        )}
                                        tone={profitTone(
                                            modules.partload.profitability,
                                        )}
                                    />
                                ) : null}
                            </>
                        ) : null}
                    </div>
                </section>
            ) : null}
        </div>
    );
}
