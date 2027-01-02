import { type Preview, type SheetInfo, type UploadRecord, type UploadResponse } from '../api/client';
import { SchedulePreview } from '../components/SchedulePreview';
import { UploadCard } from '../components/UploadCard';

export type ImportState = {
  upload: UploadRecord;
  preview: Preview | null;
  sheets: SheetInfo[];
  previewError: {
    code: string;
    detail: string;
    context?: { missing?: string[] };
  } | null;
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
 * Step 1 and 2 of the one flow: choose a workbook, then check what was read.
 *
 * This is a step, not a page — it has no title of its own, because the screen
 * already says where the operator is (steps 1-4) and what to do next (one button
 * at the end of the check). Everything here talks to `/api/uploads`; the file
 * itself lives in `storage/schedules/{id}/source.{ext}` on this machine.
 */
export function Schedules({
  imported,
  onImported,
  mappingRequested,
  onMappingOpenChange,
}: {
  imported: ImportState | null;
  onImported: (state: ImportState) => void;
  mappingRequested?: boolean;
  onMappingOpenChange?: (open: boolean) => void;
}) {

  return (
    <>
      {!imported ? (
        <div className="flow-head">
          <div>
            <h1>Where is your schedule?</h1>
            <p className="muted">
              The Bar Bending Schedule the steel was designed from — Excel, CSV or delimited text. We find the
              columns, read the quantities and check the sheet's own totals; a question is asked
              here, on this screen, before any bar is cut.
            </p>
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
          mappingOpen={mappingRequested}
          onMappingOpenChange={onMappingOpenChange}
        />
      ) : (
        <UploadCard onUploaded={(response) => onImported(stateFromResponse(response))} />
      )}
    </>
  );
}
