import { Form, Head } from '@inertiajs/react';
import { CheckCircle2, Terminal } from 'lucide-react';
import { store } from '@/actions/App/Http/Controllers/DeviceCodeController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

/**
 * Signing in `onedrop login --device` (WT-001): enter the code the command shows, see which computer it is, and allow it.
 */
export default function DeviceCode({
    email,
    code,
    device,
    done,
}: {
    email: string;
    /** The code entered, once it's been checked. */
    code: string | null;
    /** The computer that code came from. */
    device: string | null;
    done: 'allowed' | 'denied' | null;
}) {
    if (done) {
        return (
            <>
                <Head title="Sign in a computer" />
                <div className="flex items-center gap-3 rounded-lg border p-4 text-sm">
                    <CheckCircle2 className="size-5 shrink-0 text-muted-foreground" />
                    <p data-test="device-done">
                        {done === 'allowed'
                            ? 'Done. Go back to the computer: onedrop is signed in.'
                            : 'Not allowed. The computer stays signed out.'}
                    </p>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Sign in a computer" />

            {code && device ? (
                <div className="space-y-6">
                    <div className="flex items-center gap-3 rounded-lg border p-4">
                        <Terminal className="size-5 shrink-0 text-muted-foreground" />
                        <div className="min-w-0 text-sm">
                            <p
                                className="truncate font-medium"
                                data-test="device-name"
                            >
                                {device}
                            </p>
                            <p className="text-muted-foreground">
                                Signs in as {email} with code {code}
                            </p>
                        </div>
                    </div>

                    <p className="text-sm text-muted-foreground">
                        Only allow this if you just ran onedrop login on that
                        computer. It will be able to see and work on your
                        projects. You can sign it out any time in Settings →
                        Desktop app.
                    </p>

                    <div className="flex flex-col gap-2">
                        <Form {...store.form()}>
                            {({ processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="code"
                                        value={code}
                                    />
                                    <input
                                        type="hidden"
                                        name="allow"
                                        value="1"
                                    />
                                    <input
                                        type="hidden"
                                        name="confirmed"
                                        value="1"
                                    />
                                    <Button
                                        className="w-full"
                                        disabled={processing}
                                        data-test="device-allow"
                                    >
                                        {processing && <Spinner />}
                                        Allow
                                    </Button>
                                </>
                            )}
                        </Form>
                        <Form {...store.form()}>
                            <input type="hidden" name="code" value={code} />
                            <input type="hidden" name="allow" value="0" />
                            <input type="hidden" name="confirmed" value="1" />
                            <Button variant="ghost" className="w-full">
                                Don't allow
                            </Button>
                        </Form>
                    </div>
                </div>
            ) : (
                <Form {...store.form()} className="space-y-4">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="code">Code</Label>
                                <Input
                                    id="code"
                                    name="code"
                                    autoFocus
                                    autoComplete="off"
                                    placeholder="ABCD-EFGH"
                                    defaultValue={code ?? ''}
                                    className="font-mono uppercase"
                                />
                                <InputError message={errors.code} />
                            </div>
                            <input type="hidden" name="allow" value="1" />
                            <Button
                                className="w-full"
                                disabled={processing}
                                data-test="device-continue"
                            >
                                {processing && <Spinner />}
                                Continue
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </>
    );
}

DeviceCode.layout = {
    title: 'Sign in a computer',
    description: 'Enter the code onedrop login shows on the computer.',
};
