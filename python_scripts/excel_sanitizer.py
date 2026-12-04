import openpyxl


def sanitize_excel_file(file_path):
    """
    Lightweight Excel cleanup: removes freeze panes and table styling
    without iterating over every cell in large workbooks.
    """
    try:
        wb = openpyxl.load_workbook(file_path, read_only=False)
        for sheet in wb.worksheets:
            sheet.freeze_panes = None
            if hasattr(sheet, 'tables'):
                sheet.tables.clear()
        wb.save(file_path)
        wb.close()
    except Exception:
        pass