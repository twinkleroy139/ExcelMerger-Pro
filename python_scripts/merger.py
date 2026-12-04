import gc
import json
import os
import sys
import zipfile
import pandas as pd

from deduplicator import apply_deduplication
from excel_sanitizer import sanitize_excel_file
from exporter import export_master_dataframe
from normalizer import normalize_columns
from previewer import translate_error_message
from sheet_selector import load_excel_sheets


def write_status(output_path, job_id, payload):
    base_dir = os.path.dirname(output_path) or '.'
    status_file = os.path.join(base_dir, f'{job_id}.status')
    tmp_file = f'{status_file}.tmp'
    data = dict(payload)
    data.setdefault('job_id', job_id)
    try:
        with open(tmp_file, 'w', encoding='utf-8') as f:
            json.dump(data, f)
            f.flush()
            os.fsync(f.fileno())
        os.replace(tmp_file, status_file)
    except Exception:
        try:
            with open(status_file, 'w', encoding='utf-8') as f:
                f.write(json.dumps(data))
        except Exception:
            pass
    print(json.dumps(data), flush=True)


def is_job_stopped(output_path, job_id):
    base_dir = os.path.dirname(output_path) or '.'
    project_root = os.path.abspath(os.path.join(base_dir, '..'))
    candidate_flags = [
        os.path.join(base_dir, f'stop_{job_id}.flag'),
        os.path.join(base_dir, 'stop_all.flag'),
        os.path.join(project_root, 'uploads', f'stop_{job_id}.flag'),
        os.path.join(project_root, 'uploads', 'stop_all.flag'),
    ]
    return any(os.path.exists(p) for p in candidate_flags)


def cleanup_stop_flags(output_path, job_id):
    base_dir = os.path.dirname(output_path) or '.'
    project_root = os.path.abspath(os.path.join(base_dir, '..'))
    for p in [
        os.path.join(base_dir, f'stop_{job_id}.flag'),
        os.path.join(project_root, 'uploads', f'stop_{job_id}.flag'),
    ]:
        try:
            if os.path.exists(p):
                os.remove(p)
        except Exception:
            pass


def build_fix_suggestion(reason_text):
    lower = reason_text.lower()
    if "memory" in lower or "oom" in lower or "killed" in lower:
        return "Split the ZIP into smaller batches, export as .csv instead of .xlsx, or apply a row filter."
    if "zip" in lower or "badzipfile" in lower:
        return "Re-compress the files into a valid standard .zip archive and re-upload."
    if "openpyxl" in lower or "xlrd" in lower or "excel" in lower or "xml" in lower:
        return "Open and re-save the spreadsheet or disable style sanitization for that file."
    if "codec" in lower or "decode" in lower or "encoding" in lower:
        return "Save the CSV file in UTF-8 encoding and try again."
    return "Inspect the file headers/rows, test merging a single file first, or export as .csv."


def stop_now(output_path, job_id, reason="Job stopped by user request."):
    write_status(output_path, job_id, {"status": "stopped", "message": reason})
    sys.exit(0)


def apply_row_filter(df, filter_col='', filter_val=''):
    col_clean = (filter_col or '').strip().lower()
    val_clean = (filter_val or '').strip().lower()
    if not col_clean or not val_clean or df.empty:
        return df

    matched_col = None
    for c in df.columns:
        if str(c).strip().lower() == col_clean:
            matched_col = c
            break

    if matched_col is None:
        return df.iloc[0:0]

    mask = df[matched_col].fillna('').astype(str).str.lower().str.contains(val_clean, regex=False)
    return df[mask]


def merge_excel_zip(zip_path, output_path, export_fmt='xlsx', dedup_mode='full-row',
                    dedup_keys_raw='', keep_option='first', strip_styles='0',
                    sheet_mode='first', job_id='default', filter_col='', filter_val=''):
    extract_dir = os.path.join(os.path.dirname(output_path), f'extracted_files_{job_id}')
    os.makedirs(extract_dir, exist_ok=True)
    diagnostics = []

    try:
        if is_job_stopped(output_path, job_id):
            stop_now(output_path, job_id, "Job stopped before starting.")

        write_status(output_path, job_id, {"status": "running", "message": "Validating and extracting ZIP archive..."})

        if not zipfile.is_zipfile(zip_path):
            reason = "Uploaded payload is not a valid ZIP archive."
            diagnostics.append({
                "file": os.path.basename(zip_path),
                "why": reason,
                "fix": build_fix_suggestion(reason)
            })
            write_status(output_path, job_id, {"status": "error", "message": reason, "diagnostics": diagnostics})
            sys.exit(1)

        with zipfile.ZipFile(zip_path, 'r') as zip_ref:
            zip_ref.extractall(extract_dir)

        try:
            if os.path.exists(zip_path):
                os.remove(zip_path)
        except Exception:
            pass

        if is_job_stopped(output_path, job_id):
            stop_now(output_path, job_id, "Job stopped right after extraction.")

        all_files = []
        for root, dirs, files in os.walk(extract_dir):
            for file in files:
                if file.lower().endswith(('.xlsx', '.xls', '.csv')) and not file.startswith('~$'):
                    all_files.append(os.path.join(root, file))

        if not all_files:
            msg = "No valid .xlsx, .xls, or .csv files found inside the ZIP archive."
            diagnostics.append({
                "file": os.path.basename(zip_path),
                "why": msg,
                "fix": "Ensure the ZIP contains spreadsheet files (.xlsx, .xls, or .csv) and is not empty."
            })
            write_status(output_path, job_id, {"status": "error", "message": msg, "diagnostics": diagnostics})
            sys.exit(1)

        total_input_rows = 0
        master_df = None
        key_columns = [k.strip().lower() for k in dedup_keys_raw.split(',') if k.strip()]

        for idx, file in enumerate(all_files, start=1):
            if is_job_stopped(output_path, job_id):
                stop_now(output_path, job_id, "Job stopped mid-batch by user request.")

            base_name = os.path.basename(file)
            write_status(output_path, job_id, {
                "status": "running",
                "message": f"Processing file {idx}/{len(all_files)}: {base_name}"
            })
            try:
                if strip_styles == '1' and file.lower().endswith('.xlsx'):
                    sanitize_excel_file(file)

                if is_job_stopped(output_path, job_id):
                    stop_now(output_path, job_id, f"Job stopped while sanitizing {base_name}.")

                if file.lower().endswith('.csv'):
                    try:
                        df = pd.read_csv(file, encoding='utf-8', low_memory=False)
                    except UnicodeDecodeError:
                        df = pd.read_csv(file, encoding='latin1', low_memory=False)
                    dfs_to_process = [df] if not df.empty else []
                else:
                    dfs_to_process = load_excel_sheets(file, mode=sheet_mode)

                loaded_any_rows = False
                for df in dfs_to_process:
                    if is_job_stopped(output_path, job_id):
                        stop_now(output_path, job_id, f"Job stopped while reading sheets in {base_name}.")

                    if df.empty:
                        continue

                    df.columns = normalize_columns(df.columns)

                    for col in df.columns:
                        df = df[df[col].astype(str).str.strip().str.lower() != col.lower()]

                    if len(df) > 0:
                        loaded_any_rows = True
                        total_input_rows += len(df)
                        df = apply_row_filter(df, filter_col=filter_col, filter_val=filter_val)
                        if len(df) > 0:
                            if master_df is None:
                                master_df = df
                            else:
                                master_df = pd.concat([master_df, df], ignore_index=True)

                if not loaded_any_rows:
                    diagnostics.append({
                        "file": base_name,
                        "why": "File contained no non-empty data rows after header filtering.",
                        "fix": "Verify that the sheet has data below the header row."
                    })

                del dfs_to_process
                gc.collect()
            except Exception as file_err:
                err_str = str(file_err) or type(file_err).__name__
                diagnostics.append({
                    "file": base_name,
                    "why": err_str,
                    "fix": build_fix_suggestion(err_str)
                })
                continue

        if is_job_stopped(output_path, job_id):
            stop_now(output_path, job_id, "Job stopped before combining/exporting.")

        if master_df is None or master_df.empty:
            msg = "No matching rows remained after loading and filtering files in the archive."
            write_status(output_path, job_id, {"status": "error", "message": msg, "diagnostics": diagnostics})
            sys.exit(1)

        write_status(output_path, job_id, {"status": "running", "message": "Deduplicating and exporting master file..."})

        master_df = apply_deduplication(
            master_df,
            mode=dedup_mode,
            key_columns=key_columns,
            keep_option=keep_option
        )

        master_df.dropna(how='all', inplace=True)
        gc.collect()

        if is_job_stopped(output_path, job_id):
            stop_now(output_path, job_id, "Job stopped before exporting output file.")

        final_output_filename = export_master_dataframe(
            master_df,
            output_path,
            export_format=export_fmt
        )

        stats = {
            "status": "success",
            "total_files": len(all_files),
            "input_rows": total_input_rows,
            "output_rows": len(master_df),
            "duplicates_removed": max(0, total_input_rows - len(master_df)),
            "output_file": final_output_filename,
            "diagnostics": diagnostics
        }
        write_status(output_path, job_id, stats)

    except SystemExit:
        raise
    except Exception as e:
        if is_job_stopped(output_path, job_id):
            stop_now(output_path, job_id, "Job stopped by user request.")
        friendly_msg = translate_error_message(e)
        diagnostics.append({
            "file": os.path.basename(zip_path),
            "why": friendly_msg,
            "fix": build_fix_suggestion(friendly_msg)
        })
        write_status(output_path, job_id, {"status": "error", "message": friendly_msg, "diagnostics": diagnostics})
        sys.exit(1)
    finally:
        cleanup_stop_flags(output_path, job_id)
        for root, dirs, files in os.walk(extract_dir, topdown=False):
            for name in files:
                try:
                    os.remove(os.path.join(root, name))
                except Exception:
                    pass
            for name in dirs:
                try:
                    os.rmdir(os.path.join(root, name))
                except Exception:
                    pass
        try:
            os.rmdir(extract_dir)
        except Exception:
            pass
        gc.collect()


if __name__ == '__main__':
    if len(sys.argv) < 3:
        print(json.dumps({"status": "error", "message": "Missing required zip_path and output_path arguments."}), flush=True)
        sys.exit(1)

    merge_excel_zip(
        zip_path=sys.argv[1],
        output_path=sys.argv[2],
        export_fmt=sys.argv[3] if len(sys.argv) > 3 else 'xlsx',
        dedup_mode=sys.argv[4] if len(sys.argv) > 4 else 'full-row',
        dedup_keys_raw=sys.argv[5] if len(sys.argv) > 5 else '',
        keep_option=sys.argv[6] if len(sys.argv) > 6 else 'first',
        strip_styles=sys.argv[7] if len(sys.argv) > 7 else '0',
        sheet_mode=sys.argv[8] if len(sys.argv) > 8 else 'first',
        job_id=sys.argv[9] if len(sys.argv) > 9 else 'default',
        filter_col=sys.argv[10] if len(sys.argv) > 10 else '',
        filter_val=sys.argv[11] if len(sys.argv) > 11 else ''
    )