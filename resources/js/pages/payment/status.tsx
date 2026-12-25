import { Head, Link } from '@inertiajs/react';
import PublicSiteHeader from '@/components/public-site-header';

type Status =
    | 'confirmed'
    | 'awaiting_capture'
    | 'unconfirmed'
    | 'adhesion_saved';

const CONTENT: Record<Status, { title: string; paragraphs: string[] }> = {
    confirmed: {
        title: 'Votre paiement précédent a bien été reçu',
        paragraphs: [
            "Vous n'avez rien d'autre à payer : aucun nouveau paiement n'a été lancé.",
            'Un email de confirmation vous a été envoyé. Merci de votre soutien !',
            'Si vous souhaitez faire un autre paiement, vous pourrez remplir de nouveau le formulaire demain.',
        ],
    },
    adhesion_saved: {
        title: 'Votre adhésion est enregistrée',
        paragraphs: [
            "Votre coupon couvre la cotisation : vous n'avez rien à payer pour votre adhésion. Un email de confirmation vous a été envoyé.",
            "Votre don n'a pas été prélevé, car un paiement précédent est encore en cours de vérification. Pour faire un don, contactez-nous.",
        ],
    },
    awaiting_capture: {
        title: 'Votre paiement est en cours de traitement',
        paragraphs: [
            "Votre banque a accepté votre paiement, mais il n'est pas encore finalisé.",
            'Merci de ne pas payer une deuxième fois. Vous recevrez un email dès que votre paiement sera confirmé. Sans nouvelles de notre part sous deux jours, contactez-nous.',
        ],
    },
    unconfirmed: {
        title: "Votre paiement n'est pas encore confirmé",
        paragraphs: [
            "Nous n'avons pas pu vérifier votre paiement pour le moment.",
            "Si vous l'avez terminé, merci de ne pas payer une deuxième fois : vous recevrez un email dès qu'il sera confirmé. Si vous l'avez abandonné, vous pouvez réessayer dans quelques minutes.",
        ],
    },
};

export default function PaymentStatusPage({
    status,
    formUrl,
}: {
    status: Status;
    formUrl: string | null;
}) {
    const { title, paragraphs } = CONTENT[status];

    return (
        <>
            <Head title="Votre paiement – SNA" />
            <PublicSiteHeader />

            <main className="min-h-screen bg-linear-to-br from-[#e8f8f8] via-white to-[#f0f9e8] px-4 py-20">
                <div className="mx-auto max-w-lg space-y-6 rounded-3xl border border-sna-teal/30 bg-white p-10 text-center shadow-lg">
                    <h1 className="text-2xl font-bold text-sna-teal-dark">
                        {title}
                    </h1>

                    {paragraphs.map((paragraph) => (
                        <p key={paragraph} className="text-gray-500">
                            {paragraph}
                        </p>
                    ))}

                    {formUrl && (
                        <Link
                            href={formUrl}
                            className="mr-3 inline-block rounded-full bg-sna-teal px-6 py-2.5 text-sm font-semibold text-white transition hover:bg-sna-teal-dark"
                        >
                            Revenir au formulaire
                        </Link>
                    )}

                    <Link
                        href={
                            status === 'confirmed' ? '/' : '/formulaire/contact'
                        }
                        className="inline-block rounded-full border border-sna-teal/30 px-6 py-2.5 text-sm font-semibold text-sna-teal transition hover:bg-sna-teal hover:text-white"
                    >
                        {status === 'confirmed'
                            ? "Retour à l'accueil"
                            : 'Nous contacter'}
                    </Link>
                </div>
            </main>
        </>
    );
}
