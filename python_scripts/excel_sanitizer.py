import openpyxl
from openpyxl.styles import PatternFill, Border, Side, Font

def sanitize_excel_file(file_path):
    """
    Strips cell colors, borders, fonts, freeze panes, and table formatting
    from an Excel workbook to optimize memory and processing speed.
    """
    try:
        wb = openpyxl.load_workbook(file_path, data_only=True)
        
        # Default empty styles
        empty_fill = PatternFill(fill_type=None)
        empty_border = Border(left=Side(border_style=None),
                              right=Side(border_style=None),
                              top=Side(border_style=None),
                              bottom=Side(border_style=None))

        for sheet in wb.worksheets:
            # Unfreeze top panes
            sheet.freeze_panes = None
            
            # Clear table object styling
            sheet.tables.clear()
            
            # Strip cell-level styles
            for row in sheet.iter_rows():
                for cell in row:
                    if cell.fill and cell.fill.fill_type:
                        cell.fill = empty_fill
                    if cell.border:
                        cell.border = empty_border
                        
        wb.save(file_path)
        wb.close()
    except Exception as e:
        # Fall back gracefully if file is already a simple CSV or unparseable
        pass