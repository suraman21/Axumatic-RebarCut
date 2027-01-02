import { useRoute } from './lib/router';
import { Landing } from './pages/Landing';
import { Workspace } from './pages/Workspace';

/**
 * Two surfaces, one bundle: the marketing page at `/` and the workspace under
 * `/app`. PHP serves the same HTML for both (and for `/app/*`), so a deep link
 * or a refresh lands in the right place.
 */
export function App() {
  const [path] = useRoute();
  return path === '/app' || path.startsWith('/app/') ? <Workspace path={path} /> : <Landing />;
}
