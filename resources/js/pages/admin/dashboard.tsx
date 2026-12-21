import { Head, Link } from '@inertiajs/react';
import { BadgeCheck, ClipboardList, FileText, FolderTree, Handshake, Mail, Megaphone, Newspaper, Tag, Users } from 'lucide-react';
import AppLayout from '@/layouts/app-layout';
import admin from '@/routes/admin';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Admin', href: admin.dashboard() },
];

type Stats = {
    moi_aussi: number;
    soutien: number;
    partenaire: number;
    contact: number;
    adhesion: number;
    coupons: number;
    actions: number;
    action_categories: number;
    press_articles: number;
};

type MembershipYear = {
    year: number;
    members: number;
    with_coupon: number;
    collected_cents: number;
};

const formatEuros = (cents: number): string =>
    (cents / 100).toLocaleString('fr-FR', {
        style: 'currency',
        currency: 'EUR',
    });

const statCards = [
    {
        title: 'Formulaires Moi Aussi',
        key: 'moi_aussi' as const,
        icon: Users,
        href: admin.moiAussi.index(),
        color: 'text-rose-500',
        bg: 'bg-rose-50 dark:bg-rose-950/30',
    },
    {
        title: 'Formulaires Soutien',
        key: 'soutien' as const,
        icon: FileText,
        href: admin.soutien.index(),
        color: 'text-blue-500',
        bg: 'bg-blue-50 dark:bg-blue-950/30',
    },
    {
        title: 'Formulaires Partenaire',
        key: 'partenaire' as const,
        icon: Handshake,
        href: admin.partenaire.index(),
        color: 'text-emerald-500',
        bg: 'bg-emerald-50 dark:bg-emerald-950/30',
    },
    {
        title: 'Formulaires Contact',
        key: 'contact' as const,
        icon: Mail,
        href: '/@/contact',
        color: 'text-cyan-500',
        bg: 'bg-cyan-50 dark:bg-cyan-950/30',
    },
    {
        title: 'Adhésions aidants',
        key: 'adhesion' as const,
        icon: ClipboardList,
        href: admin.adhesion.index(),
        color: 'text-purple-500',
        bg: 'bg-purple-50 dark:bg-purple-950/30',
    },
    {
        title: 'Coupons',
        key: 'coupons' as const,
        icon: Tag,
        href: admin.coupons.index(),
        color: 'text-orange-500',
        bg: 'bg-orange-50 dark:bg-orange-950/30',
    },
    {
        title: 'Actions SNA',
        key: 'actions' as const,
        icon: Megaphone,
        href: admin.actions.index(),
        color: 'text-amber-500',
        bg: 'bg-amber-50 dark:bg-amber-950/30',
    },
    {
        title: 'Categories actions',
        key: 'action_categories' as const,
        icon: FolderTree,
        href: admin.actionCategories.index(),
        color: 'text-violet-500',
        bg: 'bg-violet-50 dark:bg-violet-950/30',
    },
    {
        title: 'Revue de presse',
        key: 'press_articles' as const,
        icon: Newspaper,
        href: admin.pressArticles.index(),
        color: 'text-indigo-500',
        bg: 'bg-indigo-50 dark:bg-indigo-950/30',
    },
];

export default function AdminDashboard({
    stats,
    membershipYears,
}: {
    stats: Stats;
    membershipYears: MembershipYear[];
}) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Admin — Tableau de bord" />
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight">
                        Tableau de bord
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Vue d'ensemble des soumissions de formulaires.
                    </p>
                </div>

                <section className="space-y-3">
                    <h2 className="text-lg font-semibold tracking-tight">
                        Membres par année
                    </h2>
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {membershipYears.map(
                            ({ year, members, with_coupon, collected_cents }) => (
                                <Link
                                    key={year}
                                    href={admin.adhesion.index({
                                        query: { year: String(year) },
                                    })}
                                    className="rounded-xl border p-6 transition-shadow hover:shadow-md"
                                >
                                    <div className="flex items-center justify-between">
                                        <p className="text-sm font-medium text-muted-foreground">
                                            Adhésions {year}
                                        </p>
                                        <span className="rounded-lg bg-purple-50 p-2 dark:bg-purple-950/30">
                                            <BadgeCheck className="h-5 w-5 text-purple-500" />
                                        </span>
                                    </div>
                                    <p className="mt-4 text-4xl font-bold">
                                        {members}
                                    </p>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        membre{members !== 1 ? 's' : ''}, dont{' '}
                                        {with_coupon} avec coupon
                                    </p>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {formatEuros(collected_cents)} encaissés
                                        (cotisations + dons)
                                    </p>
                                </Link>
                            ),
                        )}
                    </div>
                </section>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    {statCards.map(
                        ({ title, key, icon: Icon, href, color, bg }) => (
                            <Link
                                key={key}
                                href={href}
                                className="rounded-xl border p-6 transition-shadow hover:shadow-md"
                            >
                                <div className="flex items-center justify-between">
                                    <p className="text-sm font-medium text-muted-foreground">
                                        {title}
                                    </p>
                                    <span className={`rounded-lg p-2 ${bg}`}>
                                        <Icon className={`h-5 w-5 ${color}`} />
                                    </span>
                                </div>
                                <p className="mt-4 text-4xl font-bold">
                                    {stats[key]}
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {key === 'action_categories'
                                        ? 'categories disponibles'
                                        : key === 'press_articles'
                                          ? 'articles enregistres'
                                          : key === 'coupons'
                                            ? 'coupons disponibles'
                                            : key === 'adhesion'
                                              ? 'formulaires complétés'
                                              : 'entrees enregistrees'}
                                </p>
                            </Link>
                        ),
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
