import type { ApiError } from '../api/client';
import { Modal } from './Modal';
import { IconAlert } from './Icons';

/** A consistent, actionable error dialog for failures that need attention. */
export function ErrorModal({
  error,
  title,
  onClose,
}: {
  error: ApiError;
  title: string;
  onClose: () => void;
}) {
  return (
    <Modal title={title} onClose={onClose}>
      <div className="banner banner--danger" role="alert">
        <span className="banner__icon"><IconAlert width={15} height={15} /></span>
        <div>
          <strong>{error.message}</strong>
          {error.describe() !== error.message ? <p>{error.describe()}</p> : null}
          <p className="mono muted">{error.code}</p>
        </div>
      </div>
      <div className="row row--end">
        <button type="button" className="btn btn--primary" onClick={onClose}>Close</button>
      </div>
    </Modal>
  );
}
