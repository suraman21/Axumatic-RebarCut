import { useEffect } from 'react';
import { navigate, useRoute } from './lib/router';
import { Landing } from './pages/Landing';
import { Workspace } from './pages/Workspace';

function Redirect({ to }: { to: string }) {
  useEffect(() => {
    navigate(to, { replace: true });
  }, [to]);

  return null;
}

/** The product and workspace are available immediately, without an account. */
export function App() {
  const [path] = useRoute();
  const workspacePath = path === '/app' || path.startsWith('/app/');
  const retiredAccountPath = path === '/sign-in'
    || path.startsWith('/sign-in/')
    || path === '/sign-up'
    || path.startsWith('/sign-up/')
    || path === '/account'
    || path.startsWith('/account/')
    || path === '/auth'
    || path.startsWith('/auth/')
    || path === '/oauth'
    || path.startsWith('/oauth/');

  // Old bookmarks do not recreate an account screen. Send them straight to the
  // workspace, which starts an anonymous private browser workspace.
  if (retiredAccountPath) return <Redirect to="/app" />;
  if (workspacePath) return <Workspace path={path} />;

  return <Landing />;
}
