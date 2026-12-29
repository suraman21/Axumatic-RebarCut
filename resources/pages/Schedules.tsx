import { useState } from 'react';
import {
  ApiError,
  previewSchedule,
  type Preview,
  type SheetInfo,
  type UploadRecord,
  type UploadResponse,
} from '../api/client';
import { SchedulePreview } from '../components/SchedulePreview';
import { UploadCard } from '../components/UploadCard';
import { IconAlert, IconUpload } from '../components/Icons';
import { metres, qty, timestamp } from '../lib/format';

export type ImportState = {
  upload: UploadRecord;
  preview: Preview | null;
  sheets: SheetInfo[];
  previewError: { code: string; detail: string } | null;
};

function stateFromResponse(response: UploadResponse): ImportState {
  return {
    upload: response.upload,
    preview: response.preview,
    sheets: response.sheets,
    previewError: response.preview_error,
  };
}

/**
 * Schedules: import a workbook, check what was read, keep the ones already
 * imported. Everything here talks to `/api/uploads`; the file itself lives in
 * `storage/schedules/{id}/source.xlsx` on this machine.
 */
export function Schedules({
  imported,
  uploads,
  onImported,
  onContinue,
}: {
  imported: ImportState | null;
  uploads: UploadRecord[];
  onImported: (state: ImportState) => void;
  onContinue: () => void;
}) {
  const [opening, setOpening] = useState<string | null>(null);
  const [error, setError] = useState<ApiError | null>(null);

  async function open(record: UploadRecord): Promise<void> {
    setOpening(record.id);
    setError(null);
    try {
      // No sheet index: reopening a stored schedule re-reads it the same way the
      // upload did — the reader picks the worksheet.
      const result = await previewSchedule(record.id, {});
      onImported({
        upload: result.upload,
        preview: result.preview,
        sheets: [
          {
            index: result.preview.sheet.index,
            name: result.preview.sheet.name,
            detected_rows: result.preview.summary.rows,
            header: result.preview.header,
            sample_rows: [],
          },
        ],
        previewError: null,
      });
    } catch (failure) {
      setError(failure instanceof ApiError ? failure : new ApiError('E9000', 'That schedule could not be opened.', '', ''));
    } finally {
      setOpening(null);
    }
  }

  return (
    <>
      <div className="page-head">
        <div>
          <h1>Schedules</h1>
          <p>Bar Bending Schedule workbooks and the column mapping the reader detected.</p>
        </div>
      </div>

      {error ? (
        <div className="banner banner--danger" role="alert">
          <span className="banner__icon">
            <IconAlert width={15} height={15} />
          </span>
          <div>
            <strong>{error.message}</strong>
            {error.describe() !== error.message ? <p>{error.describe()}</p> : null}
            <p className="mono muted">{error.code}</p>
          </div>
        </div>
      ) : null}

      {imported ? (
        <SchedulePreview
          upload={imported.upload}
          preview={imported.preview}
          sheets={imported.sheets}
          previewError={imported.previewError}
          onChange={(preview, upload) =>
            onImported({ upload, preview, sheets: imported.sheets, previewError: null })
          }
          onContinue={onContinue}
        />
      ) : (
        <UploadCard onUploaded={(response) => onImported(stateFromResponse(response))} />
      )}

      {uploads.length > 0 ? (
        <div className="panel">
          <div className="panel__head">
            <h2>Imported schedules</h2>
            <span className="pill" style={{ marginLeft: 'auto' }}>
              {qty(uploads.length)} stored
            </span>
          </div>
          <div className="panel__body">
            <div className="list">
              {uploads.map((record) => (
                <button
                  type="button"
                  className="list__row"
                  key={record.id}
                  disabled={opening !== null}
                  onClick={() => void open(record)}
                >
                  <span className="list__icon">
                    <IconUpload width={15} height={15} />
                  </span>
                  <span className="list__main">
                    <strong>{record.filename}</strong>
                    <small>
                      {record.sheet?.name ? `${record.sheet.name} · ` : ''}
                      {record.stats ? `${qty(record.stats.pieces)} pieces · ${metres(record.stats.total_length_mm)} m` : 'not read'}
                      {` · ${timestamp(record.uploaded_at)}`}
                      {record.copies && record.copies > 1
                        ? ` · the same file was imported ${qty(record.copies)} times`
                        : ''}
                    </small>
                  </span>
                  <span className="list__meta">
                    {record.bars_needed ? `${qty(record.bars_needed)} bars` : 'no plan yet'}
                    <small>{opening === record.id ? 'opening…' : 'open'}</small>
                  </span>
                </button>
              ))}
            </div>
          </div>
        </div>
      ) : null}
    </>
  );
}
