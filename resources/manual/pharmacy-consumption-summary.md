# Consumption Summary date and time range

This workflow is available in the satellite IHoMIS Pharmacy application under **Report > Consumption Summary**, for pharmacy users with access to that report. The main PDIMS reports page does not currently have a corresponding Consumption Summary report.

1. Select the pharmacy **Location** and **Type/Tag**.
2. Set **From** and **To**, including both the date and time. The default is today from 00:00 to 23:59, using the application timezone.
3. The report refreshes when you finish editing each field. The end must be on or after the start. The full ending minute is included, including transactions with fractional seconds.
4. After results finish loading, select **Export** or **Print**. The selected range appears in the report heading.

If either date/time is missing or invalid, correct the field before printing or exporting. No database deployment is required for this source change.
