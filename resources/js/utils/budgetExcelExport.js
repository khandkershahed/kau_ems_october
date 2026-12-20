import { unicodeToBijoy } from './salaryNoteSummaryExport';

const CATEGORY_ORDER = [
    { category: 'Teacher', labelBn: 'শিক্ষক', subCategories: ['Professor', 'Associate Professor', 'Assistant Professor', 'Lecturer'] },
    { category: 'Officer', labelBn: 'কর্মকর্তা', subCategories: ['Grade 1-9', 'Grade 10'] },
    { category: 'Class 3', labelBn: '৩য় শ্রেণি (গ্রেড ১১-১৬)', subCategories: ['Grade 11-16'] },
    { category: 'Class 4', labelBn: '৪র্থ শ্রেণি (গ্রেড ১৭-২০)', subCategories: ['Grade 17-20'] },
];

const ALLOWANCE_FIELDS = [
    { key: 'charge_allowance', col: 'Q', labelEn: 'Charge', labelBn: 'দায়িত্ব ভাতা' },
    { key: 'conveyance_allowance', col: 'R', labelEn: 'Conveyance', labelBn: 'যাতায়াত ভাতা' },
    { key: 'education_allowance', col: 'S', labelEn: 'Education', labelBn: 'শিক্ষা সহায়ক ভাতা' },
    { key: 'hill_allowance', col: 'T', labelEn: 'Hill', labelBn: 'পাহাড়ি ভাতা' },
    { key: 'house_rent_allowance', col: 'U', labelEn: 'House Rent', labelBn: 'বাড়ি ভাড়া ভাতা' },
    { key: 'medical_allowance', col: 'V', labelEn: 'Medical', labelBn: 'চিকিৎসা ভাতা' },
    { key: 'mobile_allowance', col: 'W', labelEn: 'Mobile', labelBn: 'মোবাইল ভাতা' },
    { key: 'telephone_allowance', col: 'X', labelEn: 'Telephone', labelBn: 'টেলিফোন ভাতা' },
    { key: 'tiffin_allowance', col: 'Y', labelEn: 'Tiffin', labelBn: 'টিফিন ভাতা' },
    { key: 'washing_allowance', col: 'Z', labelEn: 'Washing', labelBn: 'ধোলাই ভাতা' },
    { key: 'intern_allowance', col: 'AA', labelEn: 'Intern', labelBn: 'ইন্টার্ন ভাতা' },
    { key: 'festival_bonus', col: 'AB', labelEn: 'Festival Bonus', labelBn: 'উৎসব ভাতা' },
    { key: 'recreation_allowance', col: 'AC', labelEn: 'Recreation', labelBn: 'শ্রান্তি বিনোদন ভাতা' },
    { key: 'bangla_new_year_allowance', col: 'AD', labelEn: 'Bangla New Year', labelBn: 'বাংলা নববর্ষ ভাতা' },
    { key: 'others_allowance', col: 'AE', labelEn: 'Others', labelBn: 'অন্যান্য ভাতা' },
];

const BANGLA_REGEX = /[\u0980-\u09FF]/;
const MONEY_FMT = '#,##0.00';
const THIN_SIDE = { style: 'thin', color: { argb: 'FF000000' } };
const THIN_BORDER = { top: THIN_SIDE, left: THIN_SIDE, bottom: THIN_SIDE, right: THIN_SIDE };

function num(v) {
    const n = Number(v || 0);
    return Number.isFinite(n) ? Math.round(n * 100) / 100 : 0;
}

function formatText(text, isBijoy) {
    const raw = String(text ?? '');
    if (!isBijoy || !raw) return raw;
    if (!BANGLA_REGEX.test(raw)) return raw;
    return unicodeToBijoy(raw);
}

function applyRowStyle(row, { fontName, fontSize = 9, bold = false, fillColor = null, fontColor = 'FF0F172A', align = null, border = true }) {
    row.eachCell({ includeEmpty: true }, (cell) => {
        cell.font = { name: fontName, size: fontSize, bold, color: { argb: fontColor } };
        if (fillColor) {
            cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: fillColor } };
        }
        if (border) {
            cell.border = THIN_BORDER;
        }
        if (align) {
            cell.alignment = align;
        }
    });
}

function applyPageSetup(ws, freezeRows = 3, freezeCols = 0) {
    ws.views = [{
        state: 'frozen',
        ySplit: freezeRows,
        xSplit: freezeCols,
        showGridLines: true,
    }];
    ws.pageSetup = {
        paperSize: 9, // A4
        orientation: 'landscape',
        fitToPage: true,
        fitToWidth: 1,
        fitToHeight: 0,
        margins: { left: 0.25, right: 0.25, top: 0.4, bottom: 0.4, header: 0.2, footer: 0.2 },
    };
}

function safeRow(rowNum) {
    const n = Number(rowNum);
    if (!Number.isInteger(n) || n < 1) {
        throw new Error(`Invalid Excel row index: ${rowNum}`);
    }
    return n;
}

function safeCell(ws, col, rowNum) {
    return ws.getCell(`${col}${safeRow(rowNum)}`);
}

function safeMerge(ws, startCol, rowNum, endCol) {
    const r = safeRow(rowNum);
    ws.mergeCells(`${startCol}${r}:${endCol}${r}`);
}

function triggerDownload(buffer, filename) {
    const blob = new Blob([buffer], {
        type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * Generate and download a styled, print-ready multi-sheet FY Revised Budget workbook (.xlsx)
 * using lazy-loaded ExcelJS.
 *
 * @param {{ fiscalYear: Object, lines: Array, vacantPosts: Array }} payload
 * @param {{ mode?: 'unicode' | 'bijoy' }} options
 */
export async function exportBudgetWorkbook({ fiscalYear, lines = [], vacantPosts = [] }, { mode = 'unicode' } = {}) {
    const ExcelJSModule = await import('exceljs');
    const ExcelJS = ExcelJSModule.default || ExcelJSModule;

    const isBijoy = mode === 'bijoy';
    const fontName = isBijoy ? 'SutonnyMJ' : 'Kalpurush';
    const fyCode = fiscalYear?.code || '2026-27';
    const t = (en, bn) => (isBijoy ? unicodeToBijoy(bn) : `${en}\n${bn}`);
    const tx = (s) => formatText(s, isBijoy);

    const wb = new ExcelJS.Workbook();
    wb.creator = 'KAU-UMS Budget Module';
    wb.created = new Date();

    const wsTop = wb.addWorksheet('Top Table 3');
    const wsDetail = wb.addWorksheet('Detail Table 3.1');
    const wsVacant = wb.addWorksheet('Vacant Posts 3.2');

    // -------------------------------------------------------------------------
    // Sheet 2: Detail Table 3.1 (ছক-৩.১) — Cols A..AG (33 columns)
    // -------------------------------------------------------------------------
    const detailHeaders = [
        t('SL', 'ক্রমিক'),
        t('ID', 'আইডি'),
        t('Name', 'নাম'),
        t('Designation', 'পদবি'),
        t('Department', 'বিভাগ/দপ্তর'),
        t('Category', 'শ্রেণি'),
        t('Grade', 'গ্রেড'),
        t('Job Status', 'চাকরির অবস্থা'),
        t('Present Post Joining', 'বর্তমান পদে যোগদান'),
        t('Appt. Type', 'নিয়োগের ধরন'),
        t('Promo.', 'পদোন্নতি'),
        t('Upgrad.', 'আপগ্রেডেশন'),
        t('DOB', 'জন্ম তারিখ'),
        t('Religion', 'ধর্ম'),
        t('Annual Basic (O)', 'বার্ষিক মূল বেতন'),
        t('Special Benefit (P)', 'বিশেষ সুবিধা'),
        ...ALLOWANCE_FIELDS.map((f) => t(`${f.labelEn} (${f.col})`, f.labelBn)),
        t('Total Allowances (AF)', 'মোট ভাতা'),
        t('Grand Total (AG)', 'সর্বমোট'),
    ];

    wsDetail.mergeCells('A1:AG1');
    const dTitle = wsDetail.getCell('A1');
    dTitle.value = isBijoy
        ? `${unicodeToBijoy('খুলনা কৃষি বিশ্ববিদ্যালয় — সংশোধিত বাজেট বিস্তারিত')} FY ${fyCode} (${unicodeToBijoy('ছক-৩.১')})`
        : `Khulna Agricultural University — Revised Budget Detail FY ${fyCode} (ছক-৩.১)`;
    dTitle.font = { name: fontName, size: 13, bold: true, color: { argb: 'FF0F172A' } };
    dTitle.alignment = { horizontal: 'center', vertical: 'middle' };
    wsDetail.getRow(1).height = 26;

    wsDetail.mergeCells('A2:AG2');
    const dSub = wsDetail.getCell('A2');
    dSub.value = isBijoy
        ? `${unicodeToBijoy('অর্থবছর:')} ${fiscalYear?.start_date || '2026-07-01'} - ${fiscalYear?.end_date || '2027-06-30'} | ${unicodeToBijoy('কেবল বর্তমান কর্মরত জনবল')}`
        : `Fiscal Year: ${fiscalYear?.start_date || '2026-07-01'} to ${fiscalYear?.end_date || '2027-06-30'} | Existing Active Staff Only`;
    dSub.font = { name: fontName, size: 10, italic: true, color: { argb: 'FF475569' } };
    dSub.alignment = { horizontal: 'center', vertical: 'middle' };
    wsDetail.getRow(2).height = 18;

    const dHeaderRow = wsDetail.addRow(detailHeaders);
    dHeaderRow.height = 38;
    applyRowStyle(dHeaderRow, {
        fontName,
        fontSize: 9,
        bold: true,
        fillColor: 'FF1E293B',
        fontColor: 'FFFFFFFF',
        align: { horizontal: 'center', vertical: 'middle', wrapText: true },
    });

    const sumCols = ['O', 'P', ...ALLOWANCE_FIELDS.map((f) => f.col), 'AF', 'AG'];
    const subTotalRefs = {};
    const catSubtotalRows = {};
    let sl = 1;

    for (const grp of CATEGORY_ORDER) {
        const subRowNumbers = [];
        let catCount = 0;
        let catBasic = 0;
        let catSb = 0;
        let catAllow = 0;
        let catGrand = 0;

        for (const sub of grp.subCategories) {
            const members = lines.filter(
                (l) => l.category_bucket === grp.category && l.sub_category_bucket === sub
            );

            // Section header row
            const secRow = wsDetail.addRow([
                isBijoy ? `${unicodeToBijoy(grp.labelBn)} — ${sub}` : `${grp.category} (${grp.labelBn}) — ${sub}`,
            ]);
            wsDetail.mergeCells(`A${secRow.number}:AG${secRow.number}`);
            secRow.height = 20;
            applyRowStyle(secRow, {
                fontName,
                fontSize: 10,
                bold: true,
                fillColor: 'FFE0E7FF',
                fontColor: 'FF1E1B4B',
                align: { horizontal: 'left', vertical: 'middle' },
            });

            const startDataRow = secRow.number + 1;
            let sBasic = 0;
            let sSb = 0;
            let sAllow = 0;
            let sGrand = 0;

            for (const m of members) {
                const basic = num(m.annual_basic_total);
                const sb = num(m.special_benefit_total);
                const allowSum = ALLOWANCE_FIELDS.reduce((acc, f) => acc + num(m[f.key]), 0);
                const grand = basic + sb + allowSum;

                const rowValues = [
                    sl++,
                    m.employee_code || '',
                    tx(m.employee_name || ''),
                    tx(m.designation_name || ''),
                    tx(m.department_name || ''),
                    isBijoy ? `${unicodeToBijoy(grp.labelBn)} - ${sub}` : `${grp.category} - ${sub}`,
                    tx(m.grade_name || ''),
                    tx(m.job_status || ''),
                    m.present_post_joining_date || m.joining_date || '',
                    tx(m.appointment_type || ''),
                    num(m.promotion_count),
                    num(m.upgradation_count),
                    m.date_of_birth || '',
                    tx(m.religion || ''),
                    basic,
                    sb,
                    ...ALLOWANCE_FIELDS.map((f) => num(m[f.key])),
                    { formula: `SUM(Q${wsDetail.rowCount + 1}:AE${wsDetail.rowCount + 1})`, result: allowSum },
                    { formula: `O${wsDetail.rowCount + 1}+P${wsDetail.rowCount + 1}+AF${wsDetail.rowCount + 1}`, result: grand },
                ];

                const r = wsDetail.addRow(rowValues);
                r.height = 18;
                applyRowStyle(r, {
                    fontName,
                    fontSize: 9,
                    align: { vertical: 'middle', wrapText: true },
                });
                for (let c = 15; c <= 33; c++) {
                    r.getCell(c).numFmt = MONEY_FMT;
                    r.getCell(c).alignment = { horizontal: 'right', vertical: 'middle' };
                }

                sBasic += basic;
                sSb += sb;
                sAllow += allowSum;
                sGrand += grand;
            }

            const endDataRow = wsDetail.rowCount;
            const subLabel = isBijoy
                ? `${unicodeToBijoy('উপ-মোট:')} ${unicodeToBijoy(grp.labelBn)} — ${sub} (${members.length})`
                : `Subtotal: ${grp.category} — ${sub} (${members.length} staff)`;

            const subRow = wsDetail.addRow([subLabel]);
            const sr = subRow.number;
            wsDetail.mergeCells(`A${sr}:N${sr}`);
            subRow.height = 20;

            for (const col of sumCols) {
                const cached = col === 'O' ? sBasic
                    : col === 'P' ? sSb
                    : col === 'AF' ? sAllow
                    : col === 'AG' ? sGrand
                    : members.reduce((acc, m) => {
                        const field = ALLOWANCE_FIELDS.find((f) => f.col === col);
                        return acc + (field ? num(m[field.key]) : 0);
                    }, 0);

                const cell = wsDetail.getCell(`${col}${sr}`);
                if (endDataRow >= startDataRow) {
                    cell.value = { formula: `SUM(${col}${startDataRow}:${col}${endDataRow})`, result: num(cached) };
                } else {
                    cell.value = 0;
                }
                cell.numFmt = MONEY_FMT;
            }

            applyRowStyle(subRow, {
                fontName,
                fontSize: 9,
                bold: true,
                fillColor: 'FFF1F5F9',
                fontColor: 'FF0F172A',
                align: { horizontal: 'right', vertical: 'middle' },
            });
            wsDetail.getCell(`A${sr}`).alignment = { horizontal: 'left', vertical: 'middle' };

            subTotalRefs[`${grp.category}::${sub}`] = {
                row: sr,
                count: members.length,
                basic: sBasic,
                sb: sSb,
                allowances: sAllow,
                grand: sGrand,
            };
            subRowNumbers.push(sr);
            catCount += members.length;
            catBasic += sBasic;
            catSb += sSb;
            catAllow += sAllow;
            catGrand += sGrand;
        }

        // Category total row
        const catLabel = isBijoy
            ? `${unicodeToBijoy('মোট')} ${unicodeToBijoy(grp.labelBn)} (${catCount})`
            : `TOTAL ${grp.category} (${grp.labelBn}) — ${catCount} staff`;
        const catRow = wsDetail.addRow([catLabel]);
        const cr = catRow.number;
        wsDetail.mergeCells(`A${cr}:N${cr}`);
        catRow.height = 21;

        for (const col of sumCols) {
            const expr = subRowNumbers.map((rn) => `${col}${rn}`).join('+');
            const cached = col === 'O' ? catBasic
                : col === 'P' ? catSb
                : col === 'AF' ? catAllow
                : col === 'AG' ? catGrand
                : 0;
            const cell = wsDetail.getCell(`${col}${cr}`);
            cell.value = { formula: expr || '0', result: num(cached) };
            cell.numFmt = MONEY_FMT;
        }
        applyRowStyle(catRow, {
            fontName,
            fontSize: 9,
            bold: true,
            fillColor: 'FFE2E8F0',
            fontColor: 'FF0F172A',
            align: { horizontal: 'right', vertical: 'middle' },
        });
        wsDetail.getCell(`A${cr}`).alignment = { horizontal: 'left', vertical: 'middle' };

        catSubtotalRows[grp.category] = { row: cr, count: catCount, basic: catBasic, sb: catSb, allowances: catAllow, grand: catGrand };
    }

    // Detail Grand Total row
    const totalStaffCount = lines.length;
    const totalBasicAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].basic, 0);
    const totalSbAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].sb, 0);
    const totalAllowAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].allowances, 0);
    const totalGrandAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].grand, 0);

    const dGrandLabel = isBijoy
        ? `${unicodeToBijoy('সর্বমোট বর্তমান জনবল')} (${totalStaffCount})`
        : `GRAND TOTAL EXISTING STAFF (${totalStaffCount})`;
    const dGrandRow = wsDetail.addRow([dGrandLabel]);
    const gr = dGrandRow.number;
    wsDetail.mergeCells(`A${gr}:N${gr}`);
    dGrandRow.height = 24;
    for (const col of sumCols) {
        const expr = CATEGORY_ORDER.map((g) => `${col}${catSubtotalRows[g.category].row}`).join('+');
        const cached = col === 'O' ? totalBasicAll
            : col === 'P' ? totalSbAll
            : col === 'AF' ? totalAllowAll
            : col === 'AG' ? totalGrandAll
            : 0;
        const cell = wsDetail.getCell(`${col}${gr}`);
        cell.value = { formula: expr, result: num(cached) };
        cell.numFmt = MONEY_FMT;
    }
    applyRowStyle(dGrandRow, {
        fontName,
        fontSize: 10,
        bold: true,
        fillColor: 'FF0F172A',
        fontColor: 'FFFFFFFF',
        align: { horizontal: 'right', vertical: 'middle' },
    });
    wsDetail.getCell(`A${gr}`).alignment = { horizontal: 'left', vertical: 'middle' };

    wsDetail.columns = detailHeaders.map((_, i) => ({
        width: i === 0 ? 6 : i === 1 ? 11 : i === 2 ? 25 : i === 3 ? 22 : i === 4 ? 22 : i >= 14 ? 15 : 13,
    }));
    applyPageSetup(wsDetail, 3, 3);

    // -------------------------------------------------------------------------
    // Sheet 1: Top Table 3 (ছক-০৩) — Existing Active Staff ONLY
    // -------------------------------------------------------------------------
    wsTop.mergeCells('A1:G1');
    const tTitle = wsTop.getCell('A1');
    tTitle.value = isBijoy
        ? `${unicodeToBijoy('খুলনা কৃষি বিশ্ববিদ্যালয় — বাজেট সারসংক্ষেপ')} FY ${fyCode} (${unicodeToBijoy('ছক-০৩')})`
        : `Khulna Agricultural University — Budget Top Table FY ${fyCode} (ছক-০৩)`;
    tTitle.font = { name: fontName, size: 13, bold: true, color: { argb: 'FF0F172A' } };
    tTitle.alignment = { horizontal: 'center', vertical: 'middle' };
    wsTop.getRow(1).height = 26;

    wsTop.mergeCells('A2:G2');
    const tSub = wsTop.getCell('A2');
    tSub.value = isBijoy
        ? unicodeToBijoy('কেবল বর্তমান কর্মরত জনবল (শূন্য/প্রস্তাবিত পদ ছক-৩.২ শীটে আলাদাভাবে প্রদর্শিত)')
        : 'Existing Active Staff Summary Only (Vacant/Proposed Posts are on Sheet 3: Vacant Posts 3.2)';
    tSub.font = { name: fontName, size: 10, italic: true, color: { argb: 'FF475569' } };
    tSub.alignment = { horizontal: 'center', vertical: 'middle' };
    wsTop.getRow(2).height = 18;

    const tHeaderRow = wsTop.addRow([
        t('Category', 'শ্রেণি'),
        t('Sub-Category', 'উপ-শ্রেণি'),
        t('Staff Count', 'জনবল'),
        t('Annual Basic (O)', 'বার্ষিক মূল বেতন'),
        t('Special Benefit (P)', 'বিশেষ সুবিধা'),
        t('Total Allowances (AF)', 'মোট ভাতা'),
        t('Grand Total (AG)', 'সর্বমোট'),
    ]);
    tHeaderRow.height = 34;
    applyRowStyle(tHeaderRow, {
        fontName,
        fontSize: 10,
        bold: true,
        fillColor: 'FF1E293B',
        fontColor: 'FFFFFFFF',
        align: { horizontal: 'center', vertical: 'middle', wrapText: true },
    });

    const topCatTotalRows = [];
    for (const grp of CATEGORY_ORDER) {
        const startSub = wsTop.rowCount + 1;
        let grpCount = 0;
        let grpBasic = 0;
        let grpSb = 0;
        let grpAllow = 0;
        let grpGrand = 0;

        for (const sub of grp.subCategories) {
            const ref = subTotalRefs[`${grp.category}::${sub}`];
            const hasRef = ref && Number.isInteger(ref.row) && ref.row >= 1;
            const nextTopRow = safeRow(wsTop.rowCount + 1);
            const row = wsTop.addRow([
                isBijoy ? unicodeToBijoy(grp.labelBn) : `${grp.category} (${grp.labelBn})`,
                sub,
                hasRef ? ref.count : 0,
                hasRef ? { formula: `'Detail Table 3.1'!O${ref.row}`, result: num(ref.basic) } : 0,
                hasRef ? { formula: `'Detail Table 3.1'!P${ref.row}`, result: num(ref.sb) } : 0,
                hasRef ? { formula: `'Detail Table 3.1'!AF${ref.row}`, result: num(ref.allowances) } : 0,
                { formula: `D${nextTopRow}+E${nextTopRow}+F${nextTopRow}`, result: hasRef ? num(ref.grand) : 0 },
            ]);
            row.height = 20;
            applyRowStyle(row, { fontName, fontSize: 10, align: { vertical: 'middle' } });
            row.getCell(3).alignment = { horizontal: 'right', vertical: 'middle' };
            for (let c = 4; c <= 7; c++) {
                row.getCell(c).numFmt = MONEY_FMT;
                row.getCell(c).alignment = { horizontal: 'right', vertical: 'middle' };
            }

            grpCount += ref.count;
            grpBasic += ref.basic;
            grpSb += ref.sb;
            grpAllow += ref.allowances;
            grpGrand += ref.grand;
        }

        const endSub = wsTop.rowCount;
        const subRow = wsTop.addRow([
            isBijoy ? `${unicodeToBijoy('উপ-মোট:')} ${unicodeToBijoy(grp.labelBn)}` : `Subtotal: ${grp.category}`,
            isBijoy ? unicodeToBijoy(grp.labelBn) : grp.labelBn,
            { formula: `SUM(C${startSub}:C${endSub})`, result: grpCount },
            { formula: `SUM(D${startSub}:D${endSub})`, result: num(grpBasic) },
            { formula: `SUM(E${startSub}:E${endSub})`, result: num(grpSb) },
            { formula: `SUM(F${startSub}:F${endSub})`, result: num(grpAllow) },
            { formula: `SUM(G${startSub}:G${endSub})`, result: num(grpGrand) },
        ]);
        subRow.height = 21;
        applyRowStyle(subRow, {
            fontName,
            fontSize: 10,
            bold: true,
            fillColor: 'FFE2E8F0',
            align: { horizontal: 'right', vertical: 'middle' },
        });
        subRow.getCell(1).alignment = { horizontal: 'left', vertical: 'middle' };
        subRow.getCell(2).alignment = { horizontal: 'left', vertical: 'middle' };
        for (let c = 4; c <= 7; c++) subRow.getCell(c).numFmt = MONEY_FMT;
        topCatTotalRows.push(subRow.number);
    }

    const tGrandRow = wsTop.addRow([
        isBijoy ? unicodeToBijoy('সর্বমোট (কেবল বর্তমান জনবল)') : 'GRAND TOTAL (Existing Staff Only)',
        '',
        { formula: topCatTotalRows.map((rn) => `C${rn}`).join('+'), result: totalStaffCount },
        { formula: topCatTotalRows.map((rn) => `D${rn}`).join('+'), result: num(totalBasicAll) },
        { formula: topCatTotalRows.map((rn) => `E${rn}`).join('+'), result: num(totalSbAll) },
        { formula: topCatTotalRows.map((rn) => `F${rn}`).join('+'), result: num(totalAllowAll) },
        { formula: topCatTotalRows.map((rn) => `G${rn}`).join('+'), result: num(totalGrandAll) },
    ]);
    tGrandRow.height = 24;
    applyRowStyle(tGrandRow, {
        fontName,
        fontSize: 11,
        bold: true,
        fillColor: 'FF0F172A',
        fontColor: 'FFFFFFFF',
        align: { horizontal: 'right', vertical: 'middle' },
    });
    tGrandRow.getCell(1).alignment = { horizontal: 'left', vertical: 'middle' };
    for (let c = 4; c <= 7; c++) tGrandRow.getCell(c).numFmt = MONEY_FMT;

    wsTop.columns = [
        { width: 28 }, { width: 22 }, { width: 12 },
        { width: 20 }, { width: 20 }, { width: 20 }, { width: 22 },
    ];
    applyPageSetup(wsTop, 3, 0);

    // -------------------------------------------------------------------------
    // Sheet 3: Vacant Posts 3.2 (ছক-৩.২)
    // -------------------------------------------------------------------------
    wsVacant.mergeCells('A1:O1');
    const vTitle = wsVacant.getCell('A1');
    vTitle.value = isBijoy
        ? `${unicodeToBijoy('খুলনা কৃষি বিশ্ববিদ্যালয় — শূন্য / প্রস্তাবিত পদ')} FY ${fyCode} (${unicodeToBijoy('ছক-৩.২')})`
        : `Khulna Agricultural University — Vacant / Proposed Posts FY ${fyCode} (ছক-৩.২)`;
    vTitle.font = { name: fontName, size: 13, bold: true, color: { argb: 'FF0F172A' } };
    vTitle.alignment = { horizontal: 'center', vertical: 'middle' };
    wsVacant.getRow(1).height = 26;

    wsVacant.mergeCells('A2:O2');
    const vSub = wsVacant.getCell('A2');
    vSub.value = isBijoy
        ? unicodeToBijoy('ছক-০৩ এর বর্তমান জনবলের সারসংক্ষেপ থেকে সম্পূর্ণ আলাদা')
        : 'Kept strictly separate from Top Table 3 (ছক-০৩) existing staff summary';
    vSub.font = { name: fontName, size: 10, italic: true, color: { argb: 'FF475569' } };
    vSub.alignment = { horizontal: 'center', vertical: 'middle' };
    wsVacant.getRow(2).height = 18;

    const vHeaderRow = wsVacant.addRow([
        t('SL', 'ক্রমিক'),
        t('Category', 'শ্রেণি'),
        t('Sub-Category', 'উপ-শ্রেণি'),
        t('Designation', 'পদবি'),
        t('Grade', 'গ্রেড'),
        t('Memo No', 'স্মারক নং'),
        t('Ad Date/Source', 'বিজ্ঞপ্তি সূত্র'),
        t('Expected Joining', 'সম্ভাব্য যোগদান'),
        t('Pay Scale', 'বেতন স্কেল'),
        t('Starting Basic', 'প্রারম্ভিক মূল বেতন'),
        t('Posts', 'পদ সংখ্যা'),
        t('Annual Basic', 'বার্ষিক মূল বেতন'),
        t('Special Benefit', 'বিশেষ সুবিধা'),
        t('Total Allowances', 'মোট ভাতা'),
        t('Grand Total', 'সর্বমোট'),
    ]);
    vHeaderRow.height = 36;
    applyRowStyle(vHeaderRow, {
        fontName,
        fontSize: 9,
        bold: true,
        fillColor: 'FF1E293B',
        fontColor: 'FFFFFFFF',
        align: { horizontal: 'center', vertical: 'middle', wrapText: true },
    });

    let vBasicSum = 0;
    let vSbSum = 0;
    let vAllowSum = 0;
    let vGrandSum = 0;
    let vPostSum = 0;

    vacantPosts.forEach((p, idx) => {
        const allowObj = p.allowance_totals_json || {};
        const allowSum = Object.values(allowObj).reduce((acc, v) => acc + num(v), 0);
        const annualBasic = num(p.annual_basic_total);
        const sb = num(p.special_benefit_total);
        const grand = annualBasic + sb + allowSum;
        const nextRow = wsVacant.rowCount + 1;

        const row = wsVacant.addRow([
            idx + 1,
            tx(p.category || ''),
            tx(p.sub_category || ''),
            tx(p.designation || ''),
            num(p.grade_number),
            tx(p.memo_no || ''),
            tx(p.ad_date_source || ''),
            p.expected_joining_date || '',
            tx(p.pay_scale_label || ''),
            num(p.starting_basic),
            num(p.post_count),
            annualBasic,
            sb,
            allowSum,
            { formula: `L${nextRow}+M${nextRow}+N${nextRow}`, result: grand },
        ]);
        row.height = 19;
        applyRowStyle(row, { fontName, fontSize: 9, align: { vertical: 'middle', wrapText: true } });
        row.getCell(10).numFmt = MONEY_FMT;
        for (let c = 12; c <= 15; c++) {
            row.getCell(c).numFmt = MONEY_FMT;
            row.getCell(c).alignment = { horizontal: 'right', vertical: 'middle' };
        }

        vPostSum += num(p.post_count);
        vBasicSum += annualBasic;
        vSbSum += sb;
        vAllowSum += allowSum;
        vGrandSum += grand;
    });

    const vEnd = wsVacant.rowCount;
    const vTotalRow = wsVacant.addRow([
        isBijoy ? unicodeToBijoy('মোট শূন্য / প্রস্তাবিত পদ') : 'TOTAL VACANT / PROPOSED POSTS',
    ]);
    const vr = safeRow(vTotalRow.number);
    safeMerge(wsVacant, 'A', vr, 'J');
    vTotalRow.height = 22;
    if (vEnd >= 4) {
        safeCell(wsVacant, 'K', vr).value = { formula: `SUM(K4:K${vEnd})`, result: vPostSum };
        safeCell(wsVacant, 'L', vr).value = { formula: `SUM(L4:L${vEnd})`, result: num(vBasicSum) };
        safeCell(wsVacant, 'M', vr).value = { formula: `SUM(M4:M${vEnd})`, result: num(vSbSum) };
        safeCell(wsVacant, 'N', vr).value = { formula: `SUM(N4:N${vEnd})`, result: num(vAllowSum) };
        safeCell(wsVacant, 'O', vr).value = { formula: `SUM(O4:O${vEnd})`, result: num(vGrandSum) };
    } else {
        safeCell(wsVacant, 'K', vr).value = 0;
        safeCell(wsVacant, 'L', vr).value = 0;
        safeCell(wsVacant, 'M', vr).value = 0;
        safeCell(wsVacant, 'N', vr).value = 0;
        safeCell(wsVacant, 'O', vr).value = 0;
    }
    applyRowStyle(vTotalRow, {
        fontName,
        fontSize: 10,
        bold: true,
        fillColor: 'FF0F172A',
        fontColor: 'FFFFFFFF',
        align: { horizontal: 'right', vertical: 'middle' },
    });
    safeCell(wsVacant, 'A', vr).alignment = { horizontal: 'left', vertical: 'middle' };
    for (let c = 12; c <= 15; c++) vTotalRow.getCell(c).numFmt = MONEY_FMT;

    wsVacant.columns = [
        { width: 8 }, { width: 14 }, { width: 18 }, { width: 24 }, { width: 9 },
        { width: 18 }, { width: 22 }, { width: 15 }, { width: 18 }, { width: 15 },
        { width: 10 }, { width: 18 }, { width: 18 }, { width: 18 }, { width: 18 },
    ];
    applyPageSetup(wsVacant, 3, 0);

    const buffer = await wb.xlsx.writeBuffer();
    const suffix = isBijoy ? 'Bijoy' : 'Unicode';
    triggerDownload(buffer, `KAU_Revised_Budget_FY_${fyCode}_${suffix}.xlsx`);
}
