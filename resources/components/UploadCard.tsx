import { useEffect, useRef, useState } from 'react';
import { ApiError, uploadSchedule, type UploadResponse } from '../api/client';
import { IconAlert, IconUpload } from './Icons';
import { ErrorModal } from './ErrorModal';
import { hasSupportedScheduleExtension, SCHEDULE_ACCEPT } from '../lib/scheduleFormats';

/**
 * The front door: choose a Bar Bending Schedule and hand it to the API.
 *
 * The file is sent as multipart to `POST /api/uploads`, which stores it, reads
 * it and answers with the sheets it found plus a preview of the rows. Errors
 * arrive as catalogue codes (`E1001` wrong type, `E1002` too big, `E1003` cannot
 * be opened) with the specific detail line underneath.
 */
export function UploadCard({ onUploaded }: { onUploaded: (result: UploadResponse) => void }) {
  const input = useRef<HTMLInputElement | null>(null);
  const [busy, setBusy] = useState(false);
  const [dragging, setDragging] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [errorOpen, setErrorOpen] = useState(false);

  useEffect(() => {
    if (error) setErrorOpen(true);
  }, [error]);

  async function send(file: File | null | undefined): Promise<void> {
    if (!file || busy) return;
    if (!hasSupportedScheduleExtension(file.name)) {
      setError(new ApiError(
        'E1001',
        'That file type is not supported.',
        'Choose an .xlsx, .xlsm, .csv or .txt schedule.',
        '',
      ));
      if (input.current) input.current.value = '';
      return;
    }
    setBusy(true);
    setError(null);
    setErrorOpen(false);
    try {
      onUploaded(await uploadSchedule(file));
    } catch (failure) {
      setError(failure instanceof ApiError ? failure : new ApiError('E9000', 'The upload failed.', '', ''));
    } finally {
      setBusy(false);
      if (input.current) input.current.value = '';
    }
  }

  return (
    <div className="panel">
      <div className="panel__head">
        <h2>Import a Bar Bending Schedule</h2>
        <span className="pill" style={{ marginLeft: 'auto' }}>
          .xlsx · .xlsm · .csv · .txt
        </span>
      </div>
      <div className="panel__body">
        {error ? (
          <div className="banner banner--danger" role="alert">
            <span className="banner__icon">
              <IconAlert width={15} height={15} />
            </span>
            <div>
              <strong>{error.message}</strong>
              {error.describe() !== error.message ? <p>{error.describe()}</p> : null}
              <p className="mono muted">{error.code}</p>
              <button type="button" className="btn btn--ghost btn--sm" onClick={() => setErrorOpen(true)}>View error</button>
            </div>
          </div>
        ) : null}

        {error && errorOpen ? (
          <ErrorModal error={error} title="Schedule import needs attention" onClose={() => setErrorOpen(false)} />
        ) : null}

        <div
          className={dragging ? 'dropzone dropzone--over' : 'dropzone'}
          onDragOver={(event) => {
            event.preventDefault();
            setDragging(true);
          }}
          onDragLeave={() => setDragging(false)}
          onDrop={(event) => {
            event.preventDefault();
            setDragging(false);
            void send(event.dataTransfer.files?.[0]);
          }}
        >
          <span className="dropzone__icon">
            <IconUpload width={20} height={20} />
          </span>
          <h3>{busy ? 'Reading the workbook…' : 'Drop the schedule here'}</h3>
          <p>
            The header row, the columns and the units are detected automatically. Nothing is stored
            outside this machine, and the file is only read — never modified.
          </p>
          <div className="row" style={{ justifyContent: 'center' }}>
            <button
              type="button"
              className="btn btn--primary btn--sm"
              disabled={busy}
              onClick={() => input.current?.click()}
            >
              {busy ? 'Uploading…' : 'Choose a file'}
            </button>
          </div>
          <input
            ref={input}
            type="file"
            accept={SCHEDULE_ACCEPT}
            className="visually-hidden"
            onChange={(event) => void send(event.target.files?.[0])}
          />
        </div>

        <p className="muted small-note">
          Supported schedules: the Axumatic footing schedule, and any sheet with a diameter, a cutting
          length and a quantity column. A title row, a note row and a <code>TOTAL</code> footer are
          fine.
        </p>
      </div>
    </div>
  );
}
