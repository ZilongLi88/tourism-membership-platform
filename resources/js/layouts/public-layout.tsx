import { ApplicationShell } from './application-shell';
import type { ShellProps } from './application-shell';

export default function PublicLayout(props: ShellProps) {
    return <ApplicationShell {...props} />;
}
