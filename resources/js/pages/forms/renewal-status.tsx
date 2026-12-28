import { Head, Link } from '@inertiajs/react';
import PublicSiteHeader from '@/components/public-site-header';
import { link as renewalLink } from '@/routes/forms/renewal';

type PageProps =
    | { status: 'invalid' | 'payment_unconfirmed' }
    | {
          status: 'renewed';
          year: number;
          memberName: string;
          donationFailed: boolean;
      };

export default function RenewalStatusPage(props: PageProps) {
    const isRenewed = props.status === 'renewed';
    const isInvalid = props.status === 'invalid';
    const isUnconfirmed = props.status === 'payment_unconfirmed';

    return (
        <>
            <Head
                title={
                    isRenewed
                        ? `Adhésion ${props.year} – SNA`
                        : 'Renouvellement – SNA'
                }
            />
            <PublicSiteHeader />

            <main className="min-h-screen bg-linear-to-br from-[#e8f8f8] via-white to-[#f0f9e8] px-4 py-20">
                <div className="mx-auto max-w-lg space-y-6 rounded-3xl border border-sna-teal/30 bg-white p-10 text-center shadow-lg">
                    <h1 className="text-2xl font-bold text-sna-teal-dark">
                        {isRenewed
                            ? `${props.memberName}, votre adhésion ${props.year} est active`
                            : isUnconfirmed
                              ? "Votre paiement n'est pas confirmé"
                              : "Ce lien de renouvellement n'est plus valable"}
                    </h1>

                    <p className="text-gray-500">
                        {isRenewed
                            ? `Vous êtes membre du Syndicat National des Aidants pour l'année ${props.year}. Vous n'avez rien d'autre à faire, merci de votre soutien !`
                            : isUnconfirmed
                              ? 'Ouvrez de nouveau le lien de renouvellement reçu par email : il vous indiquera où en est votre adhésion, et vous pourrez réessayer si besoin.'
                              : "Il a expiré ou l'adresse est incomplète. Ouvrez de nouveau le lien depuis l'email reçu, ou demandez-en un autre."}
                    </p>

                    {isRenewed && props.donationFailed && (
                        <p
                            role="alert"
                            className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800"
                        >
                            Le paiement de votre don n'a pas abouti : il n'a pas
                            été débité. Votre adhésion n'est pas concernée.
                        </p>
                    )}

                    {isInvalid && (
                        <Link
                            href={renewalLink()}
                            className="mx-auto block w-fit rounded-full bg-sna-teal px-6 py-3 text-sm font-bold text-white transition hover:bg-sna-teal-dark"
                        >
                            Recevoir un nouveau lien
                        </Link>
                    )}

                    <Link
                        href={isRenewed ? '/' : '/formulaire/contact'}
                        className="inline-block rounded-full border border-sna-teal/30 px-6 py-2.5 text-sm font-semibold text-sna-teal transition hover:bg-sna-teal hover:text-white"
                    >
                        {isRenewed ? "Retour à l'accueil" : 'Nous contacter'}
                    </Link>
                </div>
            </main>
        </>
    );
}
