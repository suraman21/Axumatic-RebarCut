import { useRoute } from './lib/router';
import { Landing } from './pages/Landing';
import { Workspace } from './pages/Workspace';

/** Public marketing page and workspace share one bundle. */
export function App() {
  const [path] = useRoute();

  if (path === '/app' || path.startsWith('/app/')) {
    return <Workspace path={path} />;
  }

  return <Landing />;
}
