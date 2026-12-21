import { Head, Link, router } from '@inertiajs/react';
import { Eye } from 'lucide-react';
import AdminTableWrapper from '@/components/admin-table-wrapper';
import FieldGroupExportDialog from '@/components/field-group-export-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import admin from '@/routes/admin';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Admin', href: admin.dashboard() },
    { title: 'Adhésions', href: admin.adhesion.index() },
];

type AdhesionEntry = {
    id: number;
    ref: string;
    renewal_year: number | null;
    nom: string;
    prenom: string;
    email: string;
    phone: string | null;
    departement: string | null;
    commune: string | null;
    aidant_type: string | null;
    created_at: string;
    payment_status: string | null;
    payment_amount_cents: number | null;
};

const paymentStatusLabel: Record<
    string,
    {
        label: string;
        variant: 'default' | 'secondary' | 'outline' | 'destructive';
    }
> = {
    captured: { label: 'Payé', variant: 'default' },
    pending: { label: 'En attente', variant: 'secondary' },
    authorized: { label: 'Autorisé', variant: 'secondary' },
    rejected: { label: 'Refusé', variant: 'destructive' },
    cancelled: { label: 'Annulé', variant: 'outline' },
};

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

export default function AdhesionIndex({
    entries,
    filters,
    years,
    fieldGroups,
}: {
    entries: Paginated<AdhesionEntry>;
    filters: { search: string; year: number | null };
    years: number[];
    fieldGroups: { key: string; label: string }[];
}) {
    const showYear = (year: string) => {
        router.get(
            admin.adhesion.index().url,
            {
                ...(filters.search ? { search: filters.search } : {}),
                ...(year !== 'all' ? { year } : {}),
            },
            { preserveState: true, replace: true },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Admin — Formulaires Adhésion" />
            <AdminTableWrapper
                title="Formulaires Adhésion Aidants"
                description={
                    filters.year
                        ? `${entries.total} membre${entries.total !== 1 ? 's' : ''} en ${filters.year} (un formulaire par membre).`
                        : `${entries.total} soumission${entries.total !== 1 ? 's' : ''} au total.`
                }
                search={filters.search ?? ''}
                searchPlaceholder="Rechercher par email, réf, nom, prénom, téléphone…"
                searchUrl={admin.adhesion.index}
                query={
                    filters.year ? { year: String(filters.year) } : undefined
                }
                pagination={entries}
                actions={
                    <>
                        <Select
                            value={filters.year ? String(filters.year) : 'all'}
                            onValueChange={showYear}
                        >
                            <SelectTrigger
                                className="h-9 w-52"
                                aria-label="Année d'adhésion"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent align="end">
                                <SelectItem value="all">
                                    Tous les formulaires
                                </SelectItem>
                                {years.map((year) => (
                                    <SelectItem key={year} value={String(year)}>
                                        Membres {year}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <FieldGroupExportDialog
                            fieldGroups={fieldGroups}
                            exportUrl={admin.adhesion.export.url}
                            search={filters.search ?? ''}
                            title="Exporter les formulaires d'adhésion"
                            paymentStatusFilter
                            membershipYears={years}
                            membershipYear={filters.year}
                        />
                    </>
                }
            >
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Réf.</TableHead>
                            <TableHead>Nom</TableHead>
                            <TableHead>Email</TableHead>
                            <TableHead>Téléphone</TableHead>
                            <TableHead>Localisation</TableHead>
                            <TableHead>Paiement</TableHead>
                            <TableHead>Montant</TableHead>
                            <TableHead>Date</TableHead>
                            <TableHead className="w-10" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {entries.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={9}
                                    className="py-10 text-center text-muted-foreground"
                                >
                                    Aucun résultat trouvé.
                                </TableCell>
                            </TableRow>
                        )}
                        {entries.data.map((entry) => (
                            <TableRow
                                key={entry.id}
                                className="cursor-pointer"
                                onClick={() =>
                                    router.visit(
                                        admin.adhesion.show(entry.id).url,
                                    )
                                }
                            >
                                <TableCell className="font-mono text-xs">
                                    {entry.ref}
                                </TableCell>
                                <TableCell>
                                    {entry.prenom} {entry.nom}
                                    {entry.renewal_year && (
                                        <Badge
                                            variant="secondary"
                                            className="ml-2"
                                        >
                                            Renouvellement {entry.renewal_year}
                                        </Badge>
                                    )}
                                </TableCell>
                                <TableCell>{entry.email}</TableCell>
                                <TableCell>{entry.phone ?? '—'}</TableCell>
                                <TableCell>
                                    {[entry.commune, entry.departement]
                                        .filter(Boolean)
                                        .join(', ') || '—'}
                                </TableCell>
                                <TableCell>
                                    {entry.payment_status ? (
                                        <Badge
                                            variant={
                                                paymentStatusLabel[
                                                    entry.payment_status
                                                ]?.variant ?? 'outline'
                                            }
                                        >
                                            {paymentStatusLabel[
                                                entry.payment_status
                                            ]?.label ?? entry.payment_status}
                                        </Badge>
                                    ) : (
                                        <span className="text-xs text-muted-foreground">
                                            —
                                        </span>
                                    )}
                                </TableCell>
                                <TableCell className="text-xs">
                                    {entry.payment_amount_cents !== null
                                        ? (
                                              entry.payment_amount_cents / 100
                                          ).toLocaleString('fr-FR', {
                                              style: 'currency',
                                              currency: 'EUR',
                                          })
                                        : '—'}
                                </TableCell>
                                <TableCell className="text-xs text-muted-foreground">
                                    {new Date(
                                        entry.created_at,
                                    ).toLocaleDateString('fr-FR')}
                                </TableCell>
                                <TableCell onClick={(e) => e.stopPropagation()}>
                                    <Button variant="ghost" size="icon" asChild>
                                        <Link
                                            href={admin.adhesion.show(entry.id)}
                                        >
                                            <Eye className="h-4 w-4" />
                                        </Link>
                                    </Button>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </AdminTableWrapper>
        </AppLayout>
    );
}
