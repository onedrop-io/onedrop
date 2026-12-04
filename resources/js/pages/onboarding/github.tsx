import { Form, Head, usePage } from '@inertiajs/react';
import { Check, CircleAlert, Info } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { GitHubMark } from '@/components/home/github-mark';
import { PendingStartNext } from '@/components/pending-start';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { skip } from '@/routes/onboarding/github';

/** What connecting GitHub now saves them later, in plain words. */
const benefits = [
    'Start from any of your repositories, private ones too',
    'Save each project to a repository of your own',
    'Review the AI’s changes as pull requests',
];

/**
 * The step after sign-up that asks about GitHub (GIT-032): connect it in one click, or skip it without needing to
 * know what it is.
 */
export default function OnboardingGitHub({
    connectUrl,
    signedInWithGitHub,
    error,
}: {
    connectUrl: string;
    signedInWithGitHub: boolean;
    error: string | null;
}) {
    // What they picked on the home page, waiting on the new-project page (HOME-004).
    const { pendingStart } = usePage().props;

    return (
        <>
            <Head title="Connect GitHub" />

            <div className="min-h-svh bg-background px-4 py-12">
                <div className="mx-auto flex max-w-xl flex-col gap-8">
                    <div className="space-y-3">
                        <AppLogoIcon className="size-8" />
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Do you use GitHub?
                        </h1>
                        <p className="text-muted-foreground">
                            {signedInWithGitHub
                                ? 'You signed in with GitHub. One more click lets OneDrop reach your repositories, so it’s ready whenever you need it.'
                                : 'GitHub is where most developers keep their code. Connect it now and it’s ready whenever you need it.'}
                        </p>
                    </div>

                    {pendingStart && <PendingStartNext start={pendingStart} />}

                    {error && (
                        <Alert variant="destructive" data-test="github-error">
                            <CircleAlert />
                            <AlertDescription>{error}</AlertDescription>
                        </Alert>
                    )}

                    <ul className="space-y-2.5">
                        {benefits.map((benefit) => (
                            <li
                                key={benefit}
                                className="flex items-start gap-2.5 text-sm"
                            >
                                <Check className="mt-0.5 size-4 shrink-0 text-green-600" />
                                {benefit}
                            </li>
                        ))}
                    </ul>

                    <div className="flex flex-col gap-3 sm:flex-row">
                        <Button asChild size="lg" data-test="connect-github">
                            <a href={connectUrl}>
                                <GitHubMark className="size-4" />
                                Connect GitHub
                            </a>
                        </Button>
                        <Form {...skip.form()}>
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    size="lg"
                                    variant="ghost"
                                    className="w-full sm:w-auto"
                                    disabled={processing}
                                    data-test="skip-github"
                                >
                                    Skip for now
                                </Button>
                            )}
                        </Form>
                    </div>

                    <div className="flex items-start gap-3 rounded-xl border border-sidebar-border/70 bg-muted/40 p-4 text-sm text-muted-foreground dark:border-sidebar-border">
                        <Info className="mt-0.5 size-4 shrink-0" />
                        <p>
                            <span className="font-medium text-foreground">
                                Not sure what GitHub is?
                            </span>{' '}
                            You don’t need it. Skip this: OneDrop keeps your
                            projects for you, and you can connect GitHub any
                            time later from a project’s Source Control.
                        </p>
                    </div>
                </div>
            </div>
        </>
    );
}
