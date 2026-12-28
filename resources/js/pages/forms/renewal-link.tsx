import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import PublicSiteHeader from '@/components/public-site-header';
import forms from '@/routes/forms';

type PageProps = {
    renewalYear: number;
};

export default function RenewalLinkPage({ renewalYear }: PageProps) {
    const [sentTo, setSentTo] = useState<string | null>(null);
    const { data, setData, submit, processing, errors, reset } = useForm({
        email: '',
    });

    function handleSubmit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        submit(forms.renewal.link.send(), {
            onSuccess: () => setSentTo(data.email),
        });
    }

    function tryAnotherAddress() {
        reset();
        setSentTo(null);
    }

    return (
        <>
            <Head title={`Renouveler mon adhésion ${renewalYear}`} />

            <div className="min-h-screen bg-linear-to-br from-[#e8f8f8] via-white to-[#f0f9e8]">
                <PublicSiteHeader />

                <main className="mx-auto w-full max-w-md px-4 py-16">
                    <div className="mb-8 text-center">
                        <h1 className="text-2xl font-bold text-gray-800">
                            Renouveler mon adhésion {renewalYear}
                        </h1>
                        <p className="mt-2 text-sm leading-relaxed text-gray-500">
                            Vous étiez membre en {renewalYear - 1} ? Entrez
                            l'adresse email de votre adhésion : nous vous
                            enverrons votre lien personnel, avec vos réponses
                            déjà remplies.
                        </p>
                    </div>

                    <div className="rounded-3xl border border-gray-100 bg-white p-8 shadow-sm">
                        {sentTo !== null ? (
                            <div
                                role="status"
                                className="space-y-4 text-center"
                            >
                                <h2 className="text-lg font-bold text-sna-teal-dark">
                                    Consultez votre boîte mail
                                </h2>
                                <p className="text-sm leading-relaxed text-gray-600">
                                    Si{' '}
                                    <strong className="break-all">
                                        {sentTo}
                                    </strong>{' '}
                                    correspond à une adhésion {renewalYear - 1},
                                    vous allez recevoir un email dans quelques
                                    minutes.
                                </p>
                                <p className="text-sm leading-relaxed text-gray-500">
                                    Rien reçu ? Vérifiez vos spams, essayez une
                                    autre adresse ou{' '}
                                    <Link
                                        href={forms.contact.page()}
                                        className="font-medium text-sna-teal-dark underline underline-offset-2"
                                    >
                                        contactez-nous
                                    </Link>
                                    .
                                </p>
                                <button
                                    type="button"
                                    onClick={tryAnotherAddress}
                                    className="rounded-full border border-sna-teal/30 px-6 py-2.5 text-sm font-semibold text-sna-teal-dark transition hover:bg-sna-teal hover:text-white"
                                >
                                    Essayer une autre adresse
                                </button>
                            </div>
                        ) : (
                            <form onSubmit={handleSubmit} className="space-y-5">
                                <div>
                                    <label
                                        htmlFor="email"
                                        className="mb-1.5 block text-sm font-semibold text-gray-700"
                                    >
                                        Adresse email *
                                    </label>
                                    <input
                                        id="email"
                                        type="email"
                                        autoComplete="email"
                                        value={data.email}
                                        onChange={(e) =>
                                            setData('email', e.target.value)
                                        }
                                        className="w-full rounded-xl border border-gray-200 px-4 py-2.5 text-sm transition focus:border-sna-teal focus:ring-2 focus:ring-sna-teal/50 focus:outline-none"
                                        placeholder="votre@email.fr"
                                        aria-invalid={Boolean(errors.email)}
                                        aria-describedby={
                                            errors.email
                                                ? 'email-error'
                                                : undefined
                                        }
                                        maxLength={255}
                                        required
                                    />
                                    {errors.email && (
                                        <p
                                            id="email-error"
                                            role="alert"
                                            className="mt-1 text-xs text-red-600"
                                        >
                                            {errors.email}
                                        </p>
                                    )}
                                </div>

                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="w-full rounded-full bg-sna-teal py-3.5 text-sm font-bold text-white shadow-lg shadow-sna-teal/20 transition-colors hover:bg-sna-teal-dark disabled:opacity-60"
                                >
                                    {processing
                                        ? 'Envoi en cours…'
                                        : 'Recevoir mon lien'}
                                </button>
                            </form>
                        )}
                    </div>

                    <p className="mt-6 text-center text-sm text-gray-500">
                        Pas encore membre ?{' '}
                        <Link
                            href={forms.adhesion.page()}
                            className="font-medium text-sna-teal-dark underline underline-offset-2"
                        >
                            Adhérer au SNA
                        </Link>
                    </p>
                </main>
            </div>
        </>
    );
}
