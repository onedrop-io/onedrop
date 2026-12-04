import { Form, Head, setLayoutProps } from '@inertiajs/react';
import TwoFactorRequiredController from '@/actions/App/Http/Controllers/Settings/TwoFactorRequiredController';
import ManagePasskeys from '@/components/manage-passkeys';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManageTwoFactor from '@/components/manage-two-factor';
import type { Props as ManageTwoFactorProps } from '@/components/manage-two-factor';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { logout } from '@/routes';

// oxfmt-ignore
type Props = {
    done: boolean;
    organizations: string[];
} & ManagePasskeysProps &
    ManageTwoFactorProps;

/** "Secure your account": setting up two-factor sign-in when it's required (AUTH-004). */
export default function TwoFactorRequired(props: Props) {
    const askedBy =
        props.organizations.length > 0
            ? `${props.organizations.join(', ')} requires two-factor sign-in.`
            : 'Your account requires two-factor sign-in.';

    setLayoutProps({
        title: props.done ? 'Your account is secured' : 'Secure your account',
        description: props.done
            ? 'Keep your recovery codes somewhere safe, then continue.'
            : `${askedBy} Add a passkey (recommended) or an authenticator app to continue.`,
    });

    return (
        <>
            <Head title="Secure your account" />

            <div className="space-y-8" data-test="two-factor-required">
                <ManagePasskeys
                    canManagePasskeys={props.canManagePasskeys}
                    passkeys={props.passkeys}
                    keepLastPasskey={!props.twoFactorEnabled}
                />

                <ManageTwoFactor
                    canManageTwoFactor={props.canManageTwoFactor}
                    requiresConfirmation={props.requiresConfirmation}
                    twoFactorEnabled={props.twoFactorEnabled}
                    keepEnabled={(props.passkeys?.length ?? 0) === 0}
                />

                {props.done && (
                    <Form {...TwoFactorRequiredController.continue.form()}>
                        {({ processing }) => (
                            <Button
                                className="w-full"
                                disabled={processing}
                                data-test="two-factor-continue"
                            >
                                Continue
                            </Button>
                        )}
                    </Form>
                )}

                <TextLink
                    href={logout()}
                    className="mx-auto block text-center text-sm"
                >
                    Log out
                </TextLink>
            </div>
        </>
    );
}
