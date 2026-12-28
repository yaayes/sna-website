import { Link } from '@inertiajs/react';
import { link as renewalLink } from '@/routes/forms/renewal';

type Props = {
    renewalYear: number;
    className?: string;
};

/** Sends last year's members to their personal link instead of the empty adhesion form. */
export default function RenewalBanner({ renewalYear, className = '' }: Props) {
    return (
        <aside
            aria-label="Renouvellement d'adhésion"
            className={`flex flex-col gap-5 rounded-3xl border border-sna-teal/30 bg-sna-teal-light p-6 sm:flex-row sm:items-center sm:justify-between sm:gap-8 sm:px-8 ${className}`}
        >
            <div className="space-y-1">
                <p className="text-lg font-bold text-gray-800">
                    Déjà membre en {renewalYear - 1} ?
                </p>
                <p className="text-sm leading-relaxed text-gray-600">
                    Pas besoin de tout remplir à nouveau : vos réponses sont
                    déjà enregistrées. Recevez par email votre lien personnel
                    pour renouveler votre adhésion {renewalYear}.
                </p>
            </div>
            <Link
                href={renewalLink()}
                className="inline-flex shrink-0 items-center justify-center rounded-full bg-sna-teal px-6 py-3 text-sm font-bold text-white shadow-md transition-colors hover:bg-sna-teal-dark"
            >
                Recevoir mon lien
            </Link>
        </aside>
    );
}
