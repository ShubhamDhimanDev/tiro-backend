import { Head } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { approve, deny } from '@/routes/passport/authorizations';

type Props = {
    clientId: string;
    clientName: string;
    redirectHost: string | null;
    email: string;
    authToken: string;
    csrfToken: string;
};

/**
 * OAuth consent for the Claude connector. Plain HTML forms rather than
 * Inertia ones: both answers redirect to another site.
 */
export default function ConnectClaude({
    clientId,
    clientName,
    redirectHost,
    email,
    authToken,
    csrfToken,
}: Props) {
    const hiddenFields = (
        <>
            <input type="hidden" name="_token" value={csrfToken} />
            <input type="hidden" name="client_id" value={clientId} />
            <input type="hidden" name="auth_token" value={authToken} />
        </>
    );

    return (
        <>
            <Head title="Connect Claude" />

            <div className="space-y-6">
                <dl className="space-y-3 rounded-lg border p-4 text-sm">
                    <div>
                        <dt className="text-muted-foreground">App</dt>
                        <dd className="font-medium break-words">
                            {clientName}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            Sends you back to
                        </dt>
                        <dd className="font-medium break-words">
                            {redirectHost ?? 'Unknown'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            Works as your account
                        </dt>
                        <dd className="font-medium break-words">{email}</dd>
                    </div>
                </dl>

                <p className="text-muted-foreground text-sm">
                    It will be able to see and change everything your staff role
                    allows, including customer details. Only continue if you
                    started this from Claude.
                </p>

                <div className="flex gap-3">
                    <form method="post" action={deny.url()} className="flex-1">
                        <input type="hidden" name="_method" value="DELETE" />
                        {hiddenFields}
                        <Button
                            type="submit"
                            variant="outline"
                            className="w-full"
                        >
                            Cancel
                        </Button>
                    </form>
                    <form
                        method="post"
                        action={approve.url()}
                        className="flex-1"
                    >
                        {hiddenFields}
                        <Button type="submit" className="w-full">
                            Connect
                        </Button>
                    </form>
                </div>
            </div>
        </>
    );
}

ConnectClaude.layout = {
    title: 'Connect Claude to the admin panel?',
    description: 'Claude is asking to use the admin panel for you.',
};
