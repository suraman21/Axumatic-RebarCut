export type ApiTokenReader = (template?: string) => Promise<string | null>;

let reader: ApiTokenReader | null = null;
let generation = 0;

const configuredTemplate = (import.meta.env.VITE_CLERK_TOKEN_TEMPLATE as string | undefined)?.trim();
const tokenTemplate = configuredTemplate ? configuredTemplate : null;

/**
 * Register the current Clerk session reader. The cleanup is generation-scoped
 * so an old React effect cannot clear a newer signed-in session's reader.
 */
export function registerApiTokenProvider(next: ApiTokenReader): () => void {
  const ownGeneration = ++generation;
  reader = next;
  return () => {
    if (generation === ownGeneration) {
      reader = null;
      generation += 1;
    }
  };
}

export async function readApiToken(): Promise<string | null> {
  const active = reader;
  if (!active) return null;
  try {
    return await active(tokenTemplate ?? undefined);
  } catch {
    // Clerk will move to a signed-out/refresh state. The protected API remains
    // fail-closed if no fresh token is available.
    return null;
  }
}
