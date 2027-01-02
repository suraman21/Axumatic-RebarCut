/**
 * The schedule formats accepted by the browser, PHP storage, and Python reader.
 * Keep this list in step with FileStore::ALLOWED_EXTENSIONS and bbs.py.
 */
export const SCHEDULE_EXTENSIONS = ['xlsx', 'xlsm', 'csv', 'txt'] as const;

export const SCHEDULE_ACCEPT = SCHEDULE_EXTENSIONS.map((extension) => `.${extension}`).join(',');

/** Return whether a filename has one of the extensions the reader supports. */
export function hasSupportedScheduleExtension(filename: string): boolean {
  const extension = filename.trim().split('.').pop()?.toLowerCase();
  return (SCHEDULE_EXTENSIONS as readonly string[]).includes(extension ?? '');
}
