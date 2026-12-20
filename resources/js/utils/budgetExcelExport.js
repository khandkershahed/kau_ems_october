import { toBanglaDigits, unicodeToBijoy } from './salaryNoteSummaryExport';

const ALLOWANCE_FIELDS = [
    { key: 'charge_allowance', detailCol: 'Q', topCol: 'F', labelEn: 'Charge', labelBn: 'দায়িত্ব ভাতা' },
    { key: 'conveyance_allowance', detailCol: 'R', topCol: 'G', labelEn: 'Conveyance', labelBn: 'যাতায়াত ভাতা' },
    { key: 'education_allowance', detailCol: 'S', topCol: 'H', labelEn: 'Education', labelBn: 'শিক্ষা সহায়ক ভাতা' },
    { key: 'hill_allowance', detailCol: 'T', topCol: 'I', labelEn: 'Hill', labelBn: 'পাহাড়ি ভাতা' },
    { key: 'house_rent_allowance', detailCol: 'U', topCol: 'J', labelEn: 'House Rent', labelBn: 'বাড়ি ভাড়া ভাতা' },
    { key: 'medical_allowance', detailCol: 'V', topCol: 'K', labelEn: 'Medical', labelBn: 'চিকিৎসা ভাতা' },
    { key: 'mobile_allowance', detailCol: 'W', topCol: 'L', labelEn: 'Mobile', labelBn: 'মোবাইল ভাতা' },
    { key: 'telephone_allowance', detailCol: 'X', topCol: 'M', labelEn: 'Telephone Cash', labelBn: 'টেলিফোন নগদায়ন ভাতা' },
    { key: 'tiffin_allowance', detailCol: 'Y', topCol: 'N', labelEn: 'Tiffin', labelBn: 'টিফিন ভাতা' },
    { key: 'washing_allowance', detailCol: 'Z', topCol: 'O', labelEn: 'Washing', labelBn: 'ধোলাই ভাতা' },
    { key: 'intern_allowance', detailCol: 'AA', topCol: 'P', labelEn: 'Intern', labelBn: 'ইন্টার্ন ভাতা' },
    { key: 'festival_bonus', detailCol: 'AB', topCol: 'Q', labelEn: 'Festival Bonus', labelBn: 'উৎসব ভাতা' },
    { key: 'recreation_allowance', detailCol: 'AC', topCol: 'R', labelEn: 'Recreation', labelBn: 'শ্রান্তি বিনোদন ভাতা' },
    { key: 'bangla_new_year_allowance', detailCol: 'AD', topCol: 'S', labelEn: 'Bangla New Year', labelBn: 'বাংলা নববর্ষ ভাতা' },
    { key: 'others_allowance', detailCol: 'AE', topCol: 'T', labelEn: 'Others', labelBn: 'অন্যান্য ভাতা' },
];

const DETAIL_SUM_COLS = [
    { key: 'annual_basic_total', detailCol: 'O', topCol: 'D' },
    { key: 'special_benefit_total', detailCol: 'P', topCol: 'E' },
    ...ALLOWANCE_FIELDS.map((f) => ({ key: f.key, detailCol: f.detailCol, topCol: f.topCol })),
    { key: 'total_allowances', detailCol: 'AF', topCol: 'U' },
    { key: 'grand_total', detailCol: 'AG', topCol: 'V' },
];

const SUB_CATEGORY_LABELS_BN = {
    Professor: 'অধ্যাপক',
    'Associate Professor': 'সহযোগী অধ্যাপক',
    'Assistant Professor': 'সহকারী অধ্যাপক',
    Lecturer: 'প্রভাষক',
    'Grade 1-9': '৯ম গ্রেড থেকে তদূর্ধ্ব',
    'Grade 10': '১০ম গ্রেড',
    'Grade 11-16': '১৬তম গ্রেড থেকে তদূর্ধ্ব',
    'Grade 17-20': '২০তম গ্রেড থেকে তদূর্ধ্ব',
};

const CATEGORY_ORDER = [
    {
        category: 'Teacher',
        labelBn: 'শিক্ষক',
        subCategories: ['Professor', 'Associate Professor', 'Assistant Professor', 'Lecturer'],
    },
    {
        category: 'Officer',
        labelBn: 'কর্মকর্তা',
        subCategories: ['Grade 1-9', 'Grade 10'],
    },
    {
        category: 'Class 3',
        labelBn: 'কর্মচারী (৩য় শ্রেণি)',
        subCategories: ['Grade 11-16'],
    },
    {
        category: 'Class 4',
        labelBn: 'কর্মচারী (৪র্থ শ্রেণি)',
        subCategories: ['Grade 17-20'],
    },
];

// Top Table 3 (ছক-০৩) groups Class 3 & Class 4 together under "3 | কর্মচারী"
const TOP_TABLE_GROUPS = [
    {
        slBn: '১',
        slEn: '1',
        labelBn: 'শিক্ষক',
        labelEn: 'Teachers',
        totalLabelBn: 'মোট শিক্ষক =',
        totalLabelEn: 'Total Teachers =',
        items: [
            { markBn: '(ক)', markEn: '(a)', category: 'Teacher', subCategory: 'Professor', labelBn: 'অধ্যাপক', labelEn: 'Professor' },
            { markBn: '(খ)', markEn: '(b)', category: 'Teacher', subCategory: 'Associate Professor', labelBn: 'সহযোগী অধ্যাপক', labelEn: 'Associate Professor' },
            { markBn: '(গ)', markEn: '(c)', category: 'Teacher', subCategory: 'Assistant Professor', labelBn: 'সহকারী অধ্যাপক', labelEn: 'Assistant Professor' },
            { markBn: '(ঘ)', markEn: '(d)', category: 'Teacher', subCategory: 'Lecturer', labelBn: 'প্রভাষক', labelEn: 'Lecturer' },
        ],
    },
    {
        slBn: '২',
        slEn: '2',
        labelBn: 'কর্মকর্তা',
        labelEn: 'Officers',
        totalLabelBn: 'মোট কর্মকর্তা =',
        totalLabelEn: 'Total Officers =',
        items: [
            { markBn: '(ক)', markEn: '(a)', category: 'Officer', subCategory: 'Grade 1-9', labelBn: '৯ম গ্রেড থেকে তদূর্ধ্ব', labelEn: 'Grade 9 & Above' },
            { markBn: '(খ)', markEn: '(b)', category: 'Officer', subCategory: 'Grade 10', labelBn: '১০ম গ্রেড', labelEn: 'Grade 10' },
        ],
    },
    {
        slBn: '৩',
        slEn: '3',
        labelBn: 'কর্মচারী',
        labelEn: 'Staff',
        totalLabelBn: 'মোট কর্মচারী =',
        totalLabelEn: 'Total Staff =',
        items: [
            { markBn: '(ক)', markEn: '(a)', category: 'Class 3', subCategory: 'Grade 11-16', labelBn: '১৬তম গ্রেড থেকে তদূর্ধ্ব', labelEn: 'Grade 11-16' },
            { markBn: '(খ)', markEn: '(b)', category: 'Class 4', subCategory: 'Grade 17-20', labelBn: '২০তম গ্রেড থেকে তদূর্ধ্ব', labelEn: 'Grade 17-20' },
        ],
    },
];

const BANGLA_REGEX = /[\u0980-\u09FF]/;
const ASCII_LETTER_REGEX = /[A-Za-z]/;
const ASCII_FONT = 'Calibri';
const UNICODE_BN_FONT = 'Kalpurush';
const BIJOY_FONT = 'SutonnyMJ';
const MONEY_FMT = '#,##0.00';
const REF_BLACK = 'FF000000';
const REF_WHITE = 'FFFFFFFF';
const REF_GRAY = 'FFD9D9D9';
const REF_PEACH = 'FFFAC090';
const REF_YELLOW = 'FFFFFF00';
const DETAIL_YELLOW_COL_INDICES = [15, 16, 32]; // O (Annual Basic), P (Special Benefit), AF (Total Allowances)
const THIN_SIDE = { style: 'thin', color: { argb: REF_BLACK } };
const THIN_BORDER = { top: THIN_SIDE, left: THIN_SIDE, bottom: THIN_SIDE, right: THIN_SIDE };

const JOB_STATUS_MAP = {
    permanent: { unicode: 'Permanent', bijoy: 'স্থায়ী' },
    study_leave_with_pay: { unicode: 'Study Leave (With Pay)', bijoy: 'বেতনসহ শিক্ষা ছুটি' },
    study_leave_with_pay_with_increment: {
        unicode: 'Study Leave (With Pay & Inc.)',
        bijoy: 'বেতন ও ইনক্রিমেন্টসহ শিক্ষা ছুটি',
    },
    ad_hoc: { unicode: 'Ad Hoc', bijoy: 'এডহক' },
    temporary: { unicode: 'Temporary', bijoy: 'অস্থায়ী' },
};

function formatJobStatus(raw, mode = 'unicode') {
    const str = String(raw ?? '').trim();
    if (!str) return '';
    const key = str.toLowerCase().replace(/[\s-]+/g, '_');
    const mapped = JOB_STATUS_MAP[key];
    if (mapped) {
        return mode === 'bijoy' ? mapped.bijoy : mapped.unicode;
    }
    if (BANGLA_REGEX.test(str)) {
        return str;
    }
    return str
        .split(/[_\s-]+/)
        .filter(Boolean)
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1).toLowerCase())
        .join(' ');
}

function formatIsoDate(raw) {
    const str = String(raw ?? '').trim();
    if (!str) return '';
    const m = str.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T\s].*)?$/);
    if (m) {
        return `${m[3]}-${m[2]}-${m[1]}`;
    }
    return str;
}

function formatGrade(raw, mode = 'unicode') {
    const str = String(raw ?? '').trim();
    if (!str) return '';
    const m = str.match(/^(?:grade[\s_-]*)?(\d+)$/i);
    if (m) {
        const numStr = m[1];
        if (mode === 'bijoy') {
            return `গ্রেড-${toBanglaDigits(numStr)}`;
        }
        return `Grade ${numStr}`;
    }
    return str;
}

function num(v) {
    const n = Number(v || 0);
    return Number.isFinite(n) ? Math.round(n * 100) / 100 : 0;
}

/**
 * Extract numeric grade (1..20) from a budget line; fallback 99 for null/unknown.
 */
function extractGradeNum(line) {
    const rawNum = parseInt(line?.grade_number, 10);
    if (Number.isInteger(rawNum) && rawNum >= 1 && rawNum <= 20) {
        return rawNum;
    }
    const nameStr = String(line?.grade_name ?? '').trim();
    if (nameStr) {
        const m = nameStr.match(/(\d+)/);
        if (m) {
            const parsed = parseInt(m[1], 10);
            if (Number.isInteger(parsed) && parsed >= 1 && parsed <= 20) {
                return parsed;
            }
        }
    }
    return 99;
}

/**
 * Sort comparator: grade ascending (1..20, then 99), then employee_code ascending
 * (numeric when both are pure digits, otherwise lexicographical).
 */
function compareByGradeThenCode(a, b) {
    const ga = extractGradeNum(a);
    const gb = extractGradeNum(b);
    if (ga !== gb) {
        return ga - gb;
    }
    const ca = String(a?.employee_code ?? '').trim();
    const cb = String(b?.employee_code ?? '').trim();
    if (ca === cb) return 0;
    if (!ca) return 1;
    if (!cb) return -1;
    const isNumA = /^\d+$/.test(ca);
    const isNumB = /^\d+$/.test(cb);
    if (isNumA && isNumB) {
        return Number(ca) - Number(cb);
    }
    return ca.localeCompare(cb, undefined, { numeric: true, sensitivity: 'base' });
}

function isPureBangla(text) {
    const s = String(text ?? '');
    return BANGLA_REGEX.test(s) && !ASCII_LETTER_REGEX.test(s);
}

/**
 * Format text and select the exact font so SutonnyMJ is NEVER applied to cells
 * containing ASCII English letters or numbers.
 */
function resolveTextAndFont(raw, isBijoy) {
    const str = String(raw ?? '');
    if (!str) {
        return { value: '', fontName: ASCII_FONT };
    }
    if (isBijoy) {
        if (isPureBangla(str)) {
            return { value: unicodeToBijoy(str), fontName: BIJOY_FONT };
        }
        return { value: str, fontName: ASCII_FONT };
    }
    return { value: str, fontName: BANGLA_REGEX.test(str) ? UNICODE_BN_FONT : ASCII_FONT };
}

function setStyledText(cell, raw, isBijoy, { size = 9, bold = false, italic = false, color = REF_BLACK, align = null, fill = null, border = false } = {}) {
    const { value, fontName } = resolveTextAndFont(raw, isBijoy);
    cell.value = value;
    cell.font = { name: fontName, size, bold, italic, color: { argb: color } };
    if (align) cell.alignment = align;
    if (fill) cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: fill } };
    if (border) cell.border = THIN_BORDER;
}

function translateGender(raw, isBijoy) {
    const s = String(raw ?? '').trim();
    if (!s) return '';
    const lower = s.toLowerCase();
    if (lower === 'male' || lower === 'm') return isBijoy ? 'পুরুষ' : 'পুরুষ';
    if (lower === 'female' || lower === 'f') return isBijoy ? 'মহিলা' : 'মহিলা';
    return s;
}

function translateSubCategory(sub, isBijoy) {
    return isBijoy ? (SUB_CATEGORY_LABELS_BN[sub] || sub) : sub;
}

function translateCategory(cat, isBijoy) {
    if (!isBijoy) return cat;
    if (cat === 'Teacher') return 'শিক্ষক';
    if (cat === 'Officer') return 'কর্মকর্তা';
    if (cat === 'Class 3') return 'কর্মচারী (৩য় শ্রেণি)';
    if (cat === 'Class 4') return 'কর্মচারী (৪র্থ শ্রেণি)';
    return cat;
}

function formatFyBn(fyCode) {
    return toBanglaDigits(String(fyCode || '2026-27'));
}

function formatBaseDateBn(fiscalYear) {
    const start = String(fiscalYear?.start_date || '2026-07-01');
    const year = start.slice(0, 4);
    const shortYear = year.slice(-2);
    return {
        fullBn: `০১ জুলাই, ${toBanglaDigits(year)}`,
        shortBn: `০১ জুলাই '${toBanglaDigits(shortYear)}`,
        fullEn: `01 July, ${year}`,
        shortEn: `01 July '${shortYear}`,
    };
}

function createZeroTotals() {
    const obj = { count: 0 };
    for (const colDef of DETAIL_SUM_COLS) {
        obj[colDef.key] = 0;
    }
    return obj;
}

function computeLineValues(m) {
    const basic = num(m.annual_basic_total);
    const sb = num(m.special_benefit_total);
    const allowances = {};
    let allowSum = 0;
    for (const f of ALLOWANCE_FIELDS) {
        const val = num(m[f.key]);
        allowances[f.key] = val;
        allowSum += val;
    }
    allowSum = num(allowSum);
    const grand = num(basic + sb + allowSum);
    return {
        annual_basic_total: basic,
        special_benefit_total: sb,
        ...allowances,
        total_allowances: allowSum,
        grand_total: grand,
    };
}

function applyRowBox(row, { fontName = ASCII_FONT, fontSize = 9, bold = false, fillColor = null, fontColor = REF_BLACK, align = null, border = true, colCount = 0 }) {
    const maxCol = Math.max(colCount, row.cellCount);
    for (let c = 1; c <= maxCol; c++) {
        const cell = row.getCell(c);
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
    }
}

function applyPageSetup(ws, freezeRows = 6, freezeCols = 0) {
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
 * Build the styled multi-sheet FY Revised Budget ExcelJS workbook.
 * Exported separately so Node verification tests can inspect cells, fonts, and formulas directly.
 *
 * @param {{ fiscalYear: Object, lines: Array, vacantPosts: Array }} payload
 * @param {{ mode?: 'unicode' | 'bijoy' }} options
 * @param {Object} [ExcelJSOverride]
 */
export async function buildBudgetWorkbook(
    { fiscalYear, lines = [], vacantPosts = [] },
    { mode = 'unicode' } = {},
    ExcelJSOverride = null
) {
    const ExcelJSModule = ExcelJSOverride || (await import('exceljs'));
    const ExcelJS = ExcelJSModule.default || ExcelJSModule;

    const isBijoy = mode === 'bijoy';
    const headerFontName = isBijoy ? BIJOY_FONT : UNICODE_BN_FONT;
    const fyCode = fiscalYear?.code || '2026-27';
    const fyBn = formatFyBn(fyCode);
    const baseDate = formatBaseDateBn(fiscalYear);

    const lbl = (en, bn) => (isBijoy ? unicodeToBijoy(bn) : `${bn}\n${en}`);
    const bnOnly = (bn) => (isBijoy ? unicodeToBijoy(bn) : bn);

    const wb = new ExcelJS.Workbook();
    wb.creator = 'KAU-UMS Budget Module';
    wb.created = new Date();

    const wsTop = wb.addWorksheet('Top Table 3');
    const wsTopGrade = wb.addWorksheet('Top Table (Grade-wise)');
    const wsDetail = wb.addWorksheet('Detail Table 3.1');
    const wsDetailGrade = wb.addWorksheet('Detail Table (Grade-wise)');
    const wsVacant = wb.addWorksheet('Vacant Posts 3.2');

    // Helper: write a single 33-column employee row to a Detail sheet
    const writeDetailEmployeeRow = (ws, slNum, m) => {
        const vals = computeLineValues(m);
        const rNum = ws.rowCount + 1;
        const displayName = m.employee_code
            ? `${m.employee_name || ''} (${m.employee_code})`
            : (m.employee_name || '');
        const genderText = translateGender(m.gender, isBijoy);
        const dobText = formatIsoDate(m.date_of_birth);
        const joiningDateText = formatIsoDate(m.joining_date);
        const currentPostJoiningText = formatIsoDate(m.present_post_joining_date || m.joining_date);
        const gradeText = formatGrade(m.grade_name || m.grade_number || '', mode);
        const postTypeText = formatJobStatus(m.appointment_type || m.job_status || '', mode);

        const rowValues = [
            slNum,                                                 // A: SL
            displayName,                                           // B: Name (Code)
            m.designation_name || '',                              // C: Designation
            dobText,                                               // D: DOB (DD-MM-YYYY)
            genderText,                                            // E: Male/Female
            m.department_name || '',                               // F: Department
            gradeText,                                             // G: Grade
            joiningDateText,                                       // H: Univ. Joining Date (DD-MM-YYYY)
            currentPostJoiningText,                                // I: Current Post Joining Date (DD-MM-YYYY)
            postTypeText,                                          // J: Post Type (formatted)
            num(m.promotion_count),                                // K: Promotions Count
            num(m.upgradation_count),                              // L: Upgradations Count
            m.pay_scale_label || '',                               // M: Pay Scale
            num(m.basic_slice_1_rate),                             // N: Basic on 01 July '26
            vals.annual_basic_total,                               // O: Annual Basic
            vals.special_benefit_total,                            // P: Special Benefit
            ...ALLOWANCE_FIELDS.map((f) => vals[f.key]),           // Q..AE: 15 Allowances
            { formula: `SUM(Q${rNum}:AE${rNum})`, result: vals.total_allowances }, // AF: Total Allowances
            { formula: `O${rNum}+P${rNum}+AF${rNum}`, result: vals.grand_total },  // AG: Grand Total
        ];

        const r = ws.addRow(rowValues);
        r.height = 19;
        applyRowBox(r, {
            fontName: ASCII_FONT,
            fontSize: 9,
            fillColor: REF_WHITE,
            fontColor: REF_BLACK,
            align: { vertical: 'middle', wrapText: true },
        });

        for (const colIdx of [2, 3, 4, 5, 6, 7, 8, 9, 10, 13]) {
            const cell = r.getCell(colIdx);
            const rawVal = cell.value;
            const isCenteredCol = colIdx === 4 || colIdx === 5 || colIdx === 7 || colIdx === 8 || colIdx === 9;
            if (typeof rawVal === 'string' && rawVal !== '') {
                setStyledText(cell, rawVal, isBijoy, {
                    size: 9,
                    color: REF_BLACK,
                    fill: REF_WHITE,
                    align: { vertical: 'middle', wrapText: true, horizontal: isCenteredCol ? 'center' : 'left' },
                    border: true,
                });
            }
        }
        r.getCell(1).alignment = { horizontal: 'center', vertical: 'middle' };
        r.getCell(11).alignment = { horizontal: 'center', vertical: 'middle' };
        r.getCell(12).alignment = { horizontal: 'center', vertical: 'middle' };
        r.getCell(14).numFmt = MONEY_FMT;
        r.getCell(14).alignment = { horizontal: 'right', vertical: 'middle' };
        for (let c = 15; c <= 33; c++) {
            const cell = r.getCell(c);
            cell.font = { name: ASCII_FONT, size: 9, color: { argb: REF_BLACK } };
            cell.numFmt = MONEY_FMT;
            cell.alignment = { horizontal: 'right', vertical: 'middle' };
            if (DETAIL_YELLOW_COL_INDICES.includes(c)) {
                cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_YELLOW } };
            }
        }

        return vals;
    };

    // Helper: write the 33-column Detail sheet title block, header row, and index row
    const setupDetailSheetHeader = (ws, sheetMark, titleSuffixBn, titleSuffixEn) => {
        ws.mergeCells('A1:AG1');
        setStyledText(
            ws.getCell('A1'),
            'বিশ্ববিদ্যালয়ের নাম : খুলনা কৃষি বিশ্ববিদ্যালয়',
            isBijoy,
            { size: 13, bold: true, align: { horizontal: 'center', vertical: 'middle' } }
        );
        ws.getRow(1).height = 24;

        ws.mergeCells('AD2:AG2');
        setStyledText(
            ws.getCell('AD2'),
            sheetMark,
            isBijoy,
            { size: 11, bold: true, align: { horizontal: 'right', vertical: 'middle' } }
        );
        ws.getRow(2).height = 18;

        ws.mergeCells('A3:AG3');
        setStyledText(
            ws.getCell('A3'),
            isBijoy
                ? `কর্মরত শিক্ষক, কর্মকর্তা ও কর্মচারীদের ${baseDate.fullBn} তারিখের মূল বেতনের ভিত্তিতে ${fyBn} অর্থবছরের সংশোধিত বাজেটে বেতন ও ভাতাদির পূর্ণ বিবরণী${titleSuffixBn}`
                : `কর্মরত শিক্ষক, কর্মকর্তা ও কর্মচারীদের ${baseDate.fullBn} তারিখের মূল বেতনের ভিত্তিতে ${fyBn} অর্থবছরের সংশোধিত বাজেটে বেতন ও ভাতাদির পূর্ণ বিবরণী${titleSuffixEn} (FY ${fyCode})`,
            isBijoy,
            { size: 10, bold: true, align: { horizontal: 'center', vertical: 'middle' } }
        );
        ws.getRow(3).height = 22;

        ws.mergeCells('AA4:AG4');
        setStyledText(
            ws.getCell('AA4'),
            '(একক টাকায়)',
            isBijoy,
            { size: 9, italic: true, color: REF_BLACK, align: { horizontal: 'right', vertical: 'middle' } }
        );
        ws.getRow(4).height = 16;

        const detailHeaders = [
            lbl('SL', 'ক্রমিক নং'),
            lbl('Name', 'নাম'),
            lbl('Designation', 'পদবী'),
            lbl('Date of Birth', 'জন্ম তারিখ'),
            lbl('Male/Female', 'পুরুষ/মহিলা'),
            lbl('Department', 'বিভাগ'),
            lbl('Grade', 'গ্রেড'),
            lbl('Univ. Joining Date', 'অত্র বিশ্ববিদ্যালয়ে যোগদানের তারিখ'),
            lbl('Current Post Joining', 'বর্তমান পদে যোগদানের তারিখ'),
            lbl('Current Post Type', 'বর্তমান পদের ধরন'),
            lbl('Promotions Count', 'পদোন্নতি প্রাপ্তির সংখ্যা'),
            lbl('Upgradations Count', 'আপগ্রেডেশন প্রাপ্তির সংখ্যা'),
            lbl('Pay Scale', 'বেতন স্কেল'),
            lbl(`Basic on ${baseDate.shortEn}`, `${baseDate.shortBn} মূল বেতন`),
            lbl('Annual Basic Total', 'বছরের জন্য মোট বেতন'),
            lbl('Special Benefit', 'বিশেষ সুবিধা ভাতা'),
            ...ALLOWANCE_FIELDS.map((f) => lbl(f.labelEn, f.labelBn)),
            lbl('Total Allowances', 'মোট ভাতাদি'),
            lbl('Grand Total Salary & Allowances', 'সর্বমোট বেতন ও ভাতাদি'),
        ];

        const dHeaderRow = ws.addRow(detailHeaders);
        dHeaderRow.height = 46;
        applyRowBox(dHeaderRow, {
            fontName: headerFontName,
            fontSize: 9,
            bold: true,
            fillColor: REF_WHITE,
            fontColor: REF_BLACK,
            align: { horizontal: 'center', vertical: 'middle', wrapText: true },
        });
        for (const cIdx of DETAIL_YELLOW_COL_INDICES) {
            dHeaderRow.getCell(cIdx).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_YELLOW } };
        }

        const dIndexRow = ws.addRow(Array.from({ length: 33 }, (_, i) => i + 1));
        dIndexRow.height = 18;
        applyRowBox(dIndexRow, {
            fontName: ASCII_FONT,
            fontSize: 9,
            bold: false,
            fillColor: REF_WHITE,
            fontColor: REF_BLACK,
            align: { horizontal: 'center', vertical: 'middle' },
        });
        for (const cIdx of DETAIL_YELLOW_COL_INDICES) {
            dIndexRow.getCell(cIdx).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_YELLOW } };
        }
    };

    const DETAIL_COLUMN_WIDTHS = [
        { width: 6 },  // A: SL
        { width: 28 }, // B: Name (Code)
        { width: 22 }, // C: Designation
        { width: 12 }, // D: DOB
        { width: 10 }, // E: Gender
        { width: 24 }, // F: Department
        { width: 12 }, // G: Grade
        { width: 14 }, // H: Univ Joining
        { width: 14 }, // I: Current Post Joining
        { width: 15 }, // J: Post Type
        { width: 9 },  // K: Promotions
        { width: 9 },  // L: Upgradations
        { width: 16 }, // M: Pay Scale
        { width: 14 }, // N: Basic 01 July '26
        ...Array.from({ length: 19 }, () => ({ width: 15 })), // O..AG
    ];

    // =========================================================================
    // Sheet 3: Detail Table 3.1 (ছক-৩.১) — Exact A..N + O..AG (33 columns)
    // =========================================================================
    setupDetailSheetHeader(wsDetail, 'ছক-৩.১', '', '');

    const subTotalRefs = {};
    const catSubtotalRows = {};
    let sl = 1;

    for (const grp of CATEGORY_ORDER) {
        const subRowNumbers = [];
        const catTotals = createZeroTotals();

        for (const sub of grp.subCategories) {
            const members = lines
                .filter((l) => l.category_bucket === grp.category && l.sub_category_bucket === sub)
                .sort(compareByGradeThenCode);

            // Section header row (matches reference yellow section banner)
            const secLabelRaw = isBijoy
                ? `${grp.labelBn} — ${SUB_CATEGORY_LABELS_BN[sub] || sub}`
                : `${grp.labelBn} — ${SUB_CATEGORY_LABELS_BN[sub] || sub} (${grp.category} / ${sub})`;
            const secRow = wsDetail.addRow(['']);
            const secRowNum = secRow.number;
            wsDetail.mergeCells(`A${secRowNum}:AG${secRowNum}`);
            secRow.height = 20;
            applyRowBox(secRow, {
                fontName: headerFontName,
                fontSize: 10,
                bold: true,
                fillColor: REF_YELLOW,
                fontColor: REF_BLACK,
                align: { horizontal: 'left', vertical: 'middle' },
                colCount: 33,
            });
            setStyledText(wsDetail.getCell(`A${secRowNum}`), secLabelRaw, isBijoy, {
                size: 10,
                bold: true,
                color: REF_BLACK,
                align: { horizontal: 'left', vertical: 'middle' },
                fill: REF_YELLOW,
                border: true,
            });

            const startDataRow = secRowNum + 1;
            const subTotals = createZeroTotals();

            for (const m of members) {
                const vals = writeDetailEmployeeRow(wsDetail, sl++, m);
                subTotals.count += 1;
                for (const colDef of DETAIL_SUM_COLS) {
                    subTotals[colDef.key] = num(subTotals[colDef.key] + vals[colDef.key]);
                }
            }

            const endDataRow = wsDetail.rowCount;
            const subLabelRaw = isBijoy
                ? `উপ-মোট: ${SUB_CATEGORY_LABELS_BN[sub] || sub} (${toBanglaDigits(members.length)} জন)`
                : `উপ-মোট / Subtotal: ${sub} (${members.length} staff)`;

            const subRow = wsDetail.addRow(['']);
            const sr = subRow.number;
            wsDetail.mergeCells(`A${sr}:N${sr}`);
            subRow.height = 20;

            applyRowBox(subRow, {
                fontName: ASCII_FONT,
                fontSize: 9,
                bold: true,
                fillColor: REF_YELLOW,
                fontColor: REF_BLACK,
                align: { horizontal: 'right', vertical: 'middle' },
                colCount: 33,
            });
            setStyledText(wsDetail.getCell(`A${sr}`), subLabelRaw, isBijoy, {
                size: 9,
                bold: true,
                color: REF_BLACK,
                fill: REF_YELLOW,
                align: { horizontal: 'left', vertical: 'middle' },
                border: true,
            });

            for (const colDef of DETAIL_SUM_COLS) {
                const cell = wsDetail.getCell(`${colDef.detailCol}${sr}`);
                if (endDataRow >= startDataRow) {
                    cell.value = {
                        formula: `SUM(${colDef.detailCol}${startDataRow}:${colDef.detailCol}${endDataRow})`,
                        result: num(subTotals[colDef.key]),
                    };
                } else {
                    cell.value = 0;
                }
                cell.font = { name: ASCII_FONT, size: 9, bold: true, color: { argb: REF_BLACK } };
                cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_YELLOW } };
                cell.numFmt = MONEY_FMT;
                cell.alignment = { horizontal: 'right', vertical: 'middle' };
            }

            subTotalRefs[`${grp.category}::${sub}`] = {
                row: sr,
                ...subTotals,
            };
            subRowNumbers.push(sr);

            catTotals.count += subTotals.count;
            for (const colDef of DETAIL_SUM_COLS) {
                catTotals[colDef.key] = num(catTotals[colDef.key] + subTotals[colDef.key]);
            }
        }

        // Category total row (matches reference light gray fill FFD9D9D9)
        const catLabelRaw = isBijoy
            ? `মোট ${grp.labelBn} (${toBanglaDigits(catTotals.count)} জন)`
            : `মোট / TOTAL ${grp.category} (${grp.labelBn}) — ${catTotals.count} staff`;
        const catRow = wsDetail.addRow(['']);
        const cr = catRow.number;
        wsDetail.mergeCells(`A${cr}:N${cr}`);
        catRow.height = 21;

        applyRowBox(catRow, {
            fontName: ASCII_FONT,
            fontSize: 9,
            bold: true,
            fillColor: REF_GRAY,
            fontColor: REF_BLACK,
            align: { horizontal: 'right', vertical: 'middle' },
            colCount: 33,
        });
        setStyledText(wsDetail.getCell(`A${cr}`), catLabelRaw, isBijoy, {
            size: 9,
            bold: true,
            color: REF_BLACK,
            fill: REF_GRAY,
            align: { horizontal: 'left', vertical: 'middle' },
            border: true,
        });

        for (const colDef of DETAIL_SUM_COLS) {
            const expr = subRowNumbers.map((rn) => `${colDef.detailCol}${rn}`).join('+');
            const cell = wsDetail.getCell(`${colDef.detailCol}${cr}`);
            cell.value = { formula: expr || '0', result: num(catTotals[colDef.key]) };
            cell.font = { name: ASCII_FONT, size: 9, bold: true, color: { argb: REF_BLACK } };
            cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_GRAY } };
            cell.numFmt = MONEY_FMT;
            cell.alignment = { horizontal: 'right', vertical: 'middle' };
        }

        catSubtotalRows[grp.category] = { row: cr, ...catTotals };
    }

    // Detail Grand Total row (matches reference peach fill FFFAC090)
    const grandTotals = createZeroTotals();
    for (const grp of CATEGORY_ORDER) {
        const ct = catSubtotalRows[grp.category];
        grandTotals.count += ct.count;
        for (const colDef of DETAIL_SUM_COLS) {
            grandTotals[colDef.key] = num(grandTotals[colDef.key] + ct[colDef.key]);
        }
    }

    const dGrandLabelRaw = isBijoy
        ? `সর্বমোট বর্তমান জনবল (${toBanglaDigits(grandTotals.count)} জন)`
        : `সর্বমোট / GRAND TOTAL EXISTING STAFF (${grandTotals.count})`;
    const dGrandRow = wsDetail.addRow(['']);
    const gr = dGrandRow.number;
    wsDetail.mergeCells(`A${gr}:N${gr}`);
    dGrandRow.height = 24;

    applyRowBox(dGrandRow, {
        fontName: ASCII_FONT,
        fontSize: 10,
        bold: true,
        fillColor: REF_PEACH,
        fontColor: REF_BLACK,
        align: { horizontal: 'right', vertical: 'middle' },
        colCount: 33,
    });
    setStyledText(wsDetail.getCell(`A${gr}`), dGrandLabelRaw, isBijoy, {
        size: 10,
        bold: true,
        color: REF_BLACK,
        fill: REF_PEACH,
        align: { horizontal: 'left', vertical: 'middle' },
        border: true,
    });

    for (const colDef of DETAIL_SUM_COLS) {
        const expr = CATEGORY_ORDER.map((g) => `${colDef.detailCol}${catSubtotalRows[g.category].row}`).join('+');
        const cell = wsDetail.getCell(`${colDef.detailCol}${gr}`);
        cell.value = { formula: expr, result: num(grandTotals[colDef.key]) };
        cell.font = { name: ASCII_FONT, size: 10, bold: true, color: { argb: REF_BLACK } };
        cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_PEACH } };
        cell.numFmt = MONEY_FMT;
        cell.alignment = { horizontal: 'right', vertical: 'middle' };
    }

    wsDetail.columns = DETAIL_COLUMN_WIDTHS;
    applyPageSetup(wsDetail, 6, 3);

    // =========================================================================
    // Sheet 4: Detail Table (Grade-wise) — Exact 33-col (A..AG), Grade 1..20 + Fallback
    // =========================================================================
    setupDetailSheetHeader(
        wsDetailGrade,
        'ছক-৩.১ (গ্রেড)',
        ' (গ্রেড ভিত্তিক)',
        ' — Grade-wise'
    );

    const gradeBuckets = new Map();
    for (const m of lines) {
        const gNum = extractGradeNum(m);
        if (!gradeBuckets.has(gNum)) {
            gradeBuckets.set(gNum, []);
        }
        gradeBuckets.get(gNum).push(m);
    }

    const gradeSubtotalRefs = {};
    const gradeSubtotalRowNumbers = [];
    const gradeGrandTotals = createZeroTotals();
    let slGrade = 1;

    const orderedGradeKeys = [...Array.from({ length: 20 }, (_, i) => i + 1), 99];
    for (const gNum of orderedGradeKeys) {
        const members = (gradeBuckets.get(gNum) || []).slice().sort(compareByGradeThenCode);
        if (members.length === 0) {
            continue;
        }

        const isUnknown = gNum === 99;
        const secLabelRaw = isUnknown
            ? (isBijoy ? 'অনির্ধারিত গ্রেড' : 'অনির্ধারিত গ্রেড (Unassigned Grade)')
            : (isBijoy
                ? `গ্রেড-${toBanglaDigits(gNum)}`
                : `গ্রেড-${toBanglaDigits(gNum)} (Grade ${gNum})`);

        const secRow = wsDetailGrade.addRow(['']);
        const secRowNum = secRow.number;
        wsDetailGrade.mergeCells(`A${secRowNum}:AG${secRowNum}`);
        secRow.height = 20;
        applyRowBox(secRow, {
            fontName: headerFontName,
            fontSize: 10,
            bold: true,
            fillColor: REF_YELLOW,
            fontColor: REF_BLACK,
            align: { horizontal: 'left', vertical: 'middle' },
            colCount: 33,
        });
        setStyledText(wsDetailGrade.getCell(`A${secRowNum}`), secLabelRaw, isBijoy, {
            size: 10,
            bold: true,
            color: REF_BLACK,
            align: { horizontal: 'left', vertical: 'middle' },
            fill: REF_YELLOW,
            border: true,
        });

        const startDataRow = secRowNum + 1;
        const subTotals = createZeroTotals();

        for (const m of members) {
            const vals = writeDetailEmployeeRow(wsDetailGrade, slGrade++, m);
            subTotals.count += 1;
            for (const colDef of DETAIL_SUM_COLS) {
                subTotals[colDef.key] = num(subTotals[colDef.key] + vals[colDef.key]);
            }
        }

        const endDataRow = wsDetailGrade.rowCount;
        const subLabelRaw = isUnknown
            ? (isBijoy
                ? `উপ-মোট: অনির্ধারিত গ্রেড (${toBanglaDigits(members.length)} জন)`
                : `উপ-মোট: অনির্ধারিত গ্রেড / Subtotal: Unassigned (${members.length} staff)`)
            : (isBijoy
                ? `উপ-মোট: গ্রেড-${toBanglaDigits(gNum)} (${toBanglaDigits(members.length)} জন)`
                : `উপ-মোট: গ্রেড-${toBanglaDigits(gNum)} / Subtotal: Grade ${gNum} (${members.length} staff)`);

        const subRow = wsDetailGrade.addRow(['']);
        const sr = subRow.number;
        wsDetailGrade.mergeCells(`A${sr}:N${sr}`);
        subRow.height = 20;
        applyRowBox(subRow, {
            fontName: ASCII_FONT,
            fontSize: 9,
            bold: true,
            fillColor: REF_YELLOW,
            fontColor: REF_BLACK,
            align: { horizontal: 'right', vertical: 'middle' },
            colCount: 33,
        });
        setStyledText(wsDetailGrade.getCell(`A${sr}`), subLabelRaw, isBijoy, {
            size: 9,
            bold: true,
            color: REF_BLACK,
            fill: REF_YELLOW,
            align: { horizontal: 'left', vertical: 'middle' },
            border: true,
        });

        for (const colDef of DETAIL_SUM_COLS) {
            const cell = wsDetailGrade.getCell(`${colDef.detailCol}${sr}`);
            cell.value = {
                formula: `SUM(${colDef.detailCol}${startDataRow}:${colDef.detailCol}${endDataRow})`,
                result: num(subTotals[colDef.key]),
            };
            cell.font = { name: ASCII_FONT, size: 9, bold: true, color: { argb: REF_BLACK } };
            cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_YELLOW } };
            cell.numFmt = MONEY_FMT;
            cell.alignment = { horizontal: 'right', vertical: 'middle' };
        }

        gradeSubtotalRefs[gNum] = { row: sr, ...subTotals };
        gradeSubtotalRowNumbers.push(sr);

        gradeGrandTotals.count += subTotals.count;
        for (const colDef of DETAIL_SUM_COLS) {
            gradeGrandTotals[colDef.key] = num(gradeGrandTotals[colDef.key] + subTotals[colDef.key]);
        }
    }

    const dgGrandLabelRaw = isBijoy
        ? `সর্বমোট বর্তমান জনবল (${toBanglaDigits(gradeGrandTotals.count)} জন)`
        : `সর্বমোট / GRAND TOTAL EXISTING STAFF (${gradeGrandTotals.count})`;
    const dgGrandRow = wsDetailGrade.addRow(['']);
    const dgGr = dgGrandRow.number;
    wsDetailGrade.mergeCells(`A${dgGr}:N${dgGr}`);
    dgGrandRow.height = 24;
    applyRowBox(dgGrandRow, {
        fontName: ASCII_FONT,
        fontSize: 10,
        bold: true,
        fillColor: REF_PEACH,
        fontColor: REF_BLACK,
        align: { horizontal: 'right', vertical: 'middle' },
        colCount: 33,
    });
    setStyledText(wsDetailGrade.getCell(`A${dgGr}`), dgGrandLabelRaw, isBijoy, {
        size: 10,
        bold: true,
        color: REF_BLACK,
        fill: REF_PEACH,
        align: { horizontal: 'left', vertical: 'middle' },
        border: true,
    });
    for (const colDef of DETAIL_SUM_COLS) {
        const expr = gradeSubtotalRowNumbers.length > 0
            ? gradeSubtotalRowNumbers.map((rn) => `${colDef.detailCol}${rn}`).join('+')
            : '0';
        const cell = wsDetailGrade.getCell(`${colDef.detailCol}${dgGr}`);
        cell.value = { formula: expr, result: num(gradeGrandTotals[colDef.key]) };
        cell.font = { name: ASCII_FONT, size: 10, bold: true, color: { argb: REF_BLACK } };
        cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: REF_PEACH } };
        cell.numFmt = MONEY_FMT;
        cell.alignment = { horizontal: 'right', vertical: 'middle' };
    }

    wsDetailGrade.columns = DETAIL_COLUMN_WIDTHS;
    applyPageSetup(wsDetailGrade, 6, 3);

    // =========================================================================
    // Sheet 1: Top Table 3 (ছক-০৩) — ALL 22 columns (A..V), Existing Staff ONLY
    // =========================================================================
    wsTop.mergeCells('A1:V1');
    setStyledText(
        wsTop.getCell('A1'),
        'বিশ্ববিদ্যালয়ের নাম : খুলনা কৃষি বিশ্ববিদ্যালয়',
        isBijoy,
        { size: 14, bold: true, align: { horizontal: 'center', vertical: 'middle' } }
    );
    wsTop.getRow(1).height = 24;

    wsTop.mergeCells('S2:V2');
    setStyledText(
        wsTop.getCell('S2'),
        'ছক-০৩',
        isBijoy,
        { size: 13, bold: true, color: REF_BLACK, align: { horizontal: 'right', vertical: 'middle' } }
    );
    wsTop.getRow(2).height = 20;

    wsTop.mergeCells('A3:V3');
    setStyledText(
        wsTop.getCell('A3'),
        isBijoy
            ? `শিক্ষক, কর্মকর্তা ও কর্মচারীদের ${baseDate.fullBn} তারিখের মূল বেতনের ভিত্তিতে ${fyBn} অর্থবছরের সংশোধিত বাজেটে বেতন ও ভাতাদির সংক্ষিপ্ত বিবরণী (টপ শিট)`
            : `শিক্ষক, কর্মকর্তা ও কর্মচারীদের ${baseDate.fullBn} তারিখের মূল বেতনের ভিত্তিতে ${fyBn} অর্থবছরের সংশোধিত বাজেটে বেতন ও ভাতাদির সংক্ষিপ্ত বিবরণী (টপ শিট) — FY ${fyCode}`,
        isBijoy,
        { size: 11, bold: true, color: REF_BLACK, align: { horizontal: 'center', vertical: 'middle' } }
    );
    wsTop.getRow(3).height = 22;

    wsTop.mergeCells('R4:V4');
    setStyledText(
        wsTop.getCell('R4'),
        '(একক টাকায়)',
        isBijoy,
        { size: 9, italic: true, color: REF_BLACK, align: { horizontal: 'right', vertical: 'middle' } }
    );
    wsTop.getRow(4).height = 16;

    // Row 5: 22 headers matching Top Table 3 & 4 (white background, bold black text, thin black borders)
    const topHeaders = [
        lbl('SL', 'ক্রমিক নং'),
        lbl('Description', 'বিবরণ'),
        lbl('Count', 'সংখ্যা'),
        lbl('Annual Total Basic', 'বছরের জন্য মোট বেতন'),
        lbl('Special Benefit', 'বিশেষ সুবিধা ভাতা'),
        ...ALLOWANCE_FIELDS.map((f) => lbl(f.labelEn, f.labelBn)),
        lbl('Total Allowances', 'মোট ভাতা'),
        lbl('Grand Total Salary & Allowances', 'সর্বমোট বেতন ও ভাতাদি'),
    ];

    const tHeaderRow = wsTop.addRow(topHeaders);
    tHeaderRow.height = 46;
    applyRowBox(tHeaderRow, {
        fontName: headerFontName,
        fontSize: 10,
        bold: true,
        fillColor: REF_WHITE,
        fontColor: REF_BLACK,
        align: { horizontal: 'center', vertical: 'middle', wrapText: true },
    });

    // Row 6: Column index row (1..20, 21(6 থেকে 20), 22(4+5+21))
    const colIndexValues = [
        ...Array.from({ length: 20 }, (_, i) => i + 1),
        isBijoy ? unicodeToBijoy('২১(৬ থেকে ২০)') : '21(6 থেকে 20)',
        isBijoy ? unicodeToBijoy('২২(৪+৫+২১)') : '22(4+5+21)',
    ];
    const tIndexRow = wsTop.addRow(colIndexValues);
    tIndexRow.height = 20;
    applyRowBox(tIndexRow, {
        fontName: ASCII_FONT,
        fontSize: 9,
        bold: false,
        fillColor: REF_WHITE,
        fontColor: REF_BLACK,
        align: { horizontal: 'center', vertical: 'middle' },
    });
    if (isBijoy) {
        tIndexRow.getCell(21).font = { name: BIJOY_FONT, size: 9, bold: false, color: { argb: REF_BLACK } };
        tIndexRow.getCell(22).font = { name: BIJOY_FONT, size: 9, bold: false, color: { argb: REF_BLACK } };
    } else {
        tIndexRow.getCell(21).font = { name: UNICODE_BN_FONT, size: 9, bold: false, color: { argb: REF_BLACK } };
    }

    const topCatTotalRows = [];

    for (const grp of TOP_TABLE_GROUPS) {
        // Category header row (e.g. 1| শিক্ষক) — white background, bold black text matching reference
        const hdrRow = wsTop.addRow(['']);
        const hr = hdrRow.number;
        applyRowBox(hdrRow, {
            fontName: ASCII_FONT,
            fontSize: 10,
            bold: true,
            fillColor: REF_WHITE,
            fontColor: REF_BLACK,
            align: { vertical: 'middle' },
            colCount: 22,
        });
        setStyledText(wsTop.getCell(`A${hr}`), isBijoy ? grp.slBn : grp.slEn, isBijoy, {
            size: 10,
            bold: true,
            color: REF_BLACK,
            fill: REF_WHITE,
            align: { horizontal: 'center', vertical: 'middle' },
            border: true,
        });
        setStyledText(
            wsTop.getCell(`B${hr}`),
            isBijoy ? grp.labelBn : `${grp.labelBn} (${grp.labelEn})`,
            isBijoy,
            {
                size: 10,
                bold: true,
                color: REF_BLACK,
                fill: REF_WHITE,
                align: { horizontal: 'left', vertical: 'middle' },
                border: true,
            }
        );
        wsTop.mergeCells(`B${hr}:V${hr}`);
        hdrRow.height = 20;

        const startSub = wsTop.rowCount + 1;
        const grpTotals = createZeroTotals();

        for (const item of grp.items) {
            const ref = subTotalRefs[`${item.category}::${item.subCategory}`];
            const hasRef = ref && Number.isInteger(ref.row) && ref.row >= 1;

            const dataRow = wsTop.addRow(['']);
            const dr = dataRow.number;
            dataRow.height = 20;
            applyRowBox(dataRow, {
                fontName: ASCII_FONT,
                fontSize: 9,
                fillColor: REF_WHITE,
                fontColor: REF_BLACK,
                align: { vertical: 'middle' },
                colCount: 22,
            });

            setStyledText(wsTop.getCell(`A${dr}`), '', isBijoy, {
                size: 9,
                color: REF_BLACK,
                fill: REF_WHITE,
                align: { horizontal: 'center', vertical: 'middle' },
                border: true,
            });
            setStyledText(
                wsTop.getCell(`B${dr}`),
                isBijoy
                    ? `${item.markBn} ${item.labelBn}`
                    : `${item.markBn} ${item.labelBn} (${item.labelEn})`,
                isBijoy,
                {
                    size: 9,
                    color: REF_BLACK,
                    fill: REF_WHITE,
                    align: { horizontal: 'left', vertical: 'middle' },
                    border: true,
                }
            );

            // Col C (3): Staff Count
            const countCell = wsTop.getCell(`C${dr}`);
            countCell.value = hasRef ? ref.count : 0;
            countCell.font = { name: ASCII_FONT, size: 9, color: { argb: REF_BLACK } };
            countCell.alignment = { horizontal: 'center', vertical: 'middle' };
            countCell.numFmt = '#,##0';

            // Cols D..V (4..22): Exact cross-sheet formulas to 'Detail Table 3.1'!O..AG{subtotalRow}
            for (const colDef of DETAIL_SUM_COLS) {
                const cell = wsTop.getCell(`${colDef.topCol}${dr}`);
                if (hasRef) {
                    cell.value = {
                        formula: `'Detail Table 3.1'!${colDef.detailCol}${ref.row}`,
                        result: num(ref[colDef.key]),
                    };
                } else {
                    cell.value = 0;
                }
                cell.font = { name: ASCII_FONT, size: 9, color: { argb: REF_BLACK } };
                cell.numFmt = MONEY_FMT;
                cell.alignment = { horizontal: 'right', vertical: 'middle' };
            }

            if (hasRef) {
                grpTotals.count += ref.count;
                for (const colDef of DETAIL_SUM_COLS) {
                    grpTotals[colDef.key] = num(grpTotals[colDef.key] + ref[colDef.key]);
                }
            }
        }

        const endSub = wsTop.rowCount;
        const totRow = wsTop.addRow(['']);
        const tr = totRow.number;
        totRow.height = 21;
        applyRowBox(totRow, {
            fontName: ASCII_FONT,
            fontSize: 9,
            bold: true,
            fillColor: REF_GRAY,
            fontColor: REF_BLACK,
            align: { horizontal: 'right', vertical: 'middle' },
            colCount: 22,
        });

        setStyledText(
            wsTop.getCell(`B${tr}`),
            isBijoy ? grp.totalLabelBn : `${grp.totalLabelBn} (${grp.totalLabelEn})`,
            isBijoy,
            {
                size: 9,
                bold: true,
                color: REF_BLACK,
                fill: REF_GRAY,
                align: { horizontal: 'right', vertical: 'middle' },
                border: true,
            }
        );

        const cTotCell = wsTop.getCell(`C${tr}`);
        cTotCell.value = { formula: `SUM(C${startSub}:C${endSub})`, result: grpTotals.count };
        cTotCell.font = { name: ASCII_FONT, size: 9, bold: true, color: { argb: REF_BLACK } };
        cTotCell.alignment = { horizontal: 'center', vertical: 'middle' };
        cTotCell.numFmt = '#,##0';

        for (const colDef of DETAIL_SUM_COLS) {
            const cell = wsTop.getCell(`${colDef.topCol}${tr}`);
            cell.value = {
                formula: `SUM(${colDef.topCol}${startSub}:${colDef.topCol}${endSub})`,
                result: num(grpTotals[colDef.key]),
            };
            cell.font = { name: ASCII_FONT, size: 9, bold: true, color: { argb: REF_BLACK } };
            cell.numFmt = MONEY_FMT;
            cell.alignment = { horizontal: 'right', vertical: 'middle' };
        }

        topCatTotalRows.push(tr);
    }

    // Grand Total row (সর্বমোট =) — matches reference peach fill FFFAC090
    const tGrandRow = wsTop.addRow(['']);
    const tgr = tGrandRow.number;
    tGrandRow.height = 24;
    applyRowBox(tGrandRow, {
        fontName: ASCII_FONT,
        fontSize: 10,
        bold: true,
        fillColor: REF_PEACH,
        fontColor: REF_BLACK,
        align: { horizontal: 'right', vertical: 'middle' },
        colCount: 22,
    });

    setStyledText(
        wsTop.getCell(`B${tgr}`),
        isBijoy ? 'সর্বমোট =' : 'সর্বমোট / GRAND TOTAL =',
        isBijoy,
        {
            size: 10,
            bold: true,
            color: REF_BLACK,
            fill: REF_PEACH,
            align: { horizontal: 'right', vertical: 'middle' },
            border: true,
        }
    );

    const grandCountCell = wsTop.getCell(`C${tgr}`);
    grandCountCell.value = {
        formula: topCatTotalRows.map((rn) => `C${rn}`).join('+'),
        result: grandTotals.count,
    };
    grandCountCell.font = { name: ASCII_FONT, size: 10, bold: true, color: { argb: REF_BLACK } };
    grandCountCell.alignment = { horizontal: 'center', vertical: 'middle' };
    grandCountCell.numFmt = '#,##0';

    for (const colDef of DETAIL_SUM_COLS) {
        const cell = wsTop.getCell(`${colDef.topCol}${tgr}`);
        cell.value = {
            formula: topCatTotalRows.map((rn) => `${colDef.topCol}${rn}`).join('+'),
            result: num(grandTotals[colDef.key]),
        };
        cell.font = { name: ASCII_FONT, size: 10, bold: true, color: { argb: REF_BLACK } };
        cell.numFmt = MONEY_FMT;
        cell.alignment = { horizontal: 'right', vertical: 'middle' };
    }

    // Footer note (বিঃ দ্রঃ)
    const noteRow = wsTop.addRow(['']);
    const nr = noteRow.number;
    wsTop.mergeCells(`A${nr}:V${nr}`);
    noteRow.height = 24;
    setStyledText(
        wsTop.getCell(`A${nr}`),
        isBijoy
            ? 'বিঃ দ্রঃ কেবল বর্তমান কর্মরত জনবলের বেতন ও ভাতাদি এই ছকে অন্তর্ভুক্ত। শূন্য/প্রস্তাবিত পদের তথ্য ছক-৩.২ শীটে আলাদাভাবে প্রদর্শিত হয়েছে।'
            : 'বিঃ দ্রঃ কেবল বর্তমান কর্মরত জনবলের বেতন ও ভাতাদি এই ছকে অন্তর্ভুক্ত। শূন্য/প্রস্তাবিত পদের তথ্য Vacant Posts 3.2 (ছক-৩.২) শীটে আলাদাভাবে প্রদর্শিত হয়েছে।',
        isBijoy,
        {
            size: 9,
            bold: true,
            italic: true,
            color: REF_BLACK,
            align: { horizontal: 'left', vertical: 'middle', wrapText: true },
        }
    );

    wsTop.columns = [
        { width: 8 },  // A: SL
        { width: 28 }, // B: Description
        { width: 9 },  // C: Count
        ...Array.from({ length: 19 }, () => ({ width: 14 })), // D..V
    ];
    applyPageSetup(wsTop, 6, 2);

    // =========================================================================
    // Sheet 2: Top Table (Grade-wise) — Exact 22 columns (A..V), Grades 1..20 + Fallback
    // =========================================================================
    wsTopGrade.mergeCells('A1:V1');
    setStyledText(
        wsTopGrade.getCell('A1'),
        'বিশ্ববিদ্যালয়ের নাম : খুলনা কৃষি বিশ্ববিদ্যালয়',
        isBijoy,
        { size: 14, bold: true, align: { horizontal: 'center', vertical: 'middle' } }
    );
    wsTopGrade.getRow(1).height = 24;

    wsTopGrade.mergeCells('S2:V2');
    setStyledText(
        wsTopGrade.getCell('S2'),
        'ছক-০৩ (গ্রেড)',
        isBijoy,
        { size: 13, bold: true, color: REF_BLACK, align: { horizontal: 'right', vertical: 'middle' } }
    );
    wsTopGrade.getRow(2).height = 20;

    wsTopGrade.mergeCells('A3:V3');
    setStyledText(
        wsTopGrade.getCell('A3'),
        isBijoy
            ? `শিক্ষক, কর্মকর্তা ও কর্মচারীদের ${baseDate.fullBn} তারিখের মূল বেতনের ভিত্তিতে ${fyBn} অর্থবছরের সংশোধিত বাজেটে বেতন ও ভাতাদির গ্রেড ভিত্তিক সংক্ষিপ্ত বিবরণী`
            : `শিক্ষক, কর্মকর্তা ও কর্মচারীদের ${baseDate.fullBn} তারিখের মূল বেতনের ভিত্তিতে ${fyBn} অর্থবছরের সংশোধিত বাজেটে বেতন ও ভাতাদির গ্রেড ভিত্তিক সংক্ষিপ্ত বিবরণী (Grade-wise) — FY ${fyCode}`,
        isBijoy,
        { size: 11, bold: true, color: REF_BLACK, align: { horizontal: 'center', vertical: 'middle' } }
    );
    wsTopGrade.getRow(3).height = 22;

    wsTopGrade.mergeCells('R4:V4');
    setStyledText(
        wsTopGrade.getCell('R4'),
        '(একক টাকায়)',
        isBijoy,
        { size: 9, italic: true, color: REF_BLACK, align: { horizontal: 'right', vertical: 'middle' } }
    );
    wsTopGrade.getRow(4).height = 16;

    const tgHeaderRow = wsTopGrade.addRow(topHeaders);
    tgHeaderRow.height = 46;
    applyRowBox(tgHeaderRow, {
        fontName: headerFontName,
        fontSize: 10,
        bold: true,
        fillColor: REF_WHITE,
        fontColor: REF_BLACK,
        align: { horizontal: 'center', vertical: 'middle', wrapText: true },
    });

    const tgIndexRow = wsTopGrade.addRow(colIndexValues);
    tgIndexRow.height = 20;
    applyRowBox(tgIndexRow, {
        fontName: ASCII_FONT,
        fontSize: 9,
        bold: false,
        fillColor: REF_WHITE,
        fontColor: REF_BLACK,
        align: { horizontal: 'center', vertical: 'middle' },
    });
    if (isBijoy) {
        tgIndexRow.getCell(21).font = { name: BIJOY_FONT, size: 9, bold: false, color: { argb: REF_BLACK } };
        tgIndexRow.getCell(22).font = { name: BIJOY_FONT, size: 9, bold: false, color: { argb: REF_BLACK } };
    } else {
        tgIndexRow.getCell(21).font = { name: UNICODE_BN_FONT, size: 9, bold: false, color: { argb: REF_BLACK } };
    }

    const topGradeRowsToShow = Array.from({ length: 20 }, (_, i) => i + 1);
    if (gradeSubtotalRefs[99]) {
        topGradeRowsToShow.push(99);
    }

    const tgDataStart = wsTopGrade.rowCount + 1;
    let tgSeq = 1;
    for (const gNum of topGradeRowsToShow) {
        const ref = gradeSubtotalRefs[gNum];
        const hasRef = ref && Number.isInteger(ref.row) && ref.row >= 1;
        const isUnknown = gNum === 99;

        const dataRow = wsTopGrade.addRow(['']);
        const dr = dataRow.number;
        dataRow.height = 20;
        applyRowBox(dataRow, {
            fontName: ASCII_FONT,
            fontSize: 9,
            fillColor: REF_WHITE,
            fontColor: REF_BLACK,
            align: { vertical: 'middle' },
            colCount: 22,
        });

        setStyledText(
            wsTopGrade.getCell(`A${dr}`),
            isBijoy ? toBanglaDigits(tgSeq) : String(tgSeq),
            isBijoy,
            {
                size: 9,
                color: REF_BLACK,
                fill: REF_WHITE,
                align: { horizontal: 'center', vertical: 'middle' },
                border: true,
            }
        );
        tgSeq++;

        const gradeDesc = isUnknown
            ? (isBijoy ? 'অনির্ধারিত গ্রেড' : 'অনির্ধারিত গ্রেড (Unassigned Grade)')
            : (isBijoy ? `গ্রেড-${toBanglaDigits(gNum)}` : `গ্রেড-${toBanglaDigits(gNum)} (Grade ${gNum})`);

        setStyledText(wsTopGrade.getCell(`B${dr}`), gradeDesc, isBijoy, {
            size: 9,
            color: REF_BLACK,
            fill: REF_WHITE,
            align: { horizontal: 'left', vertical: 'middle' },
            border: true,
        });

        const countCell = wsTopGrade.getCell(`C${dr}`);
        countCell.value = hasRef ? ref.count : 0;
        countCell.font = { name: ASCII_FONT, size: 9, color: { argb: REF_BLACK } };
        countCell.alignment = { horizontal: 'center', vertical: 'middle' };
        countCell.numFmt = '#,##0';

        for (const colDef of DETAIL_SUM_COLS) {
            const cell = wsTopGrade.getCell(`${colDef.topCol}${dr}`);
            if (hasRef) {
                cell.value = {
                    formula: `'Detail Table (Grade-wise)'!${colDef.detailCol}${ref.row}`,
                    result: num(ref[colDef.key]),
                };
            } else {
                cell.value = 0;
            }
            cell.font = { name: ASCII_FONT, size: 9, color: { argb: REF_BLACK } };
            cell.numFmt = MONEY_FMT;
            cell.alignment = { horizontal: 'right', vertical: 'middle' };
        }
    }
    const tgDataEnd = wsTopGrade.rowCount;

    const tgGrandRow = wsTopGrade.addRow(['']);
    const tgrG = tgGrandRow.number;
    tgGrandRow.height = 24;
    applyRowBox(tgGrandRow, {
        fontName: ASCII_FONT,
        fontSize: 10,
        bold: true,
        fillColor: REF_PEACH,
        fontColor: REF_BLACK,
        align: { horizontal: 'right', vertical: 'middle' },
        colCount: 22,
    });

    setStyledText(
        wsTopGrade.getCell(`B${tgrG}`),
        isBijoy ? 'সর্বমোট =' : 'সর্বমোট / GRAND TOTAL =',
        isBijoy,
        {
            size: 10,
            bold: true,
            color: REF_BLACK,
            fill: REF_PEACH,
            align: { horizontal: 'right', vertical: 'middle' },
            border: true,
        }
    );

    const tgCountGrand = wsTopGrade.getCell(`C${tgrG}`);
    tgCountGrand.value = {
        formula: `SUM(C${tgDataStart}:C${tgDataEnd})`,
        result: gradeGrandTotals.count,
    };
    tgCountGrand.font = { name: ASCII_FONT, size: 10, bold: true, color: { argb: REF_BLACK } };
    tgCountGrand.alignment = { horizontal: 'center', vertical: 'middle' };
    tgCountGrand.numFmt = '#,##0';

    for (const colDef of DETAIL_SUM_COLS) {
        const cell = wsTopGrade.getCell(`${colDef.topCol}${tgrG}`);
        cell.value = {
            formula: `SUM(${colDef.topCol}${tgDataStart}:${colDef.topCol}${tgDataEnd})`,
            result: num(gradeGrandTotals[colDef.key]),
        };
        cell.font = { name: ASCII_FONT, size: 10, bold: true, color: { argb: REF_BLACK } };
        cell.numFmt = MONEY_FMT;
        cell.alignment = { horizontal: 'right', vertical: 'middle' };
    }

    const tgNoteRow = wsTopGrade.addRow(['']);
    const tgnr = tgNoteRow.number;
    wsTopGrade.mergeCells(`A${tgnr}:V${tgnr}`);
    tgNoteRow.height = 24;
    setStyledText(
        wsTopGrade.getCell(`A${tgnr}`),
        isBijoy
            ? 'বিঃ দ্রঃ বর্তমান ডাটাবেস গ্রেড অনুযায়ী জনবল শ্রেণিবিন্যাস করা হয়েছে; তবে প্রদর্শিত অর্থ সংশোধিত/প্রাক্কলিত অর্থবছরের বাজেট হিসাব প্রতিফলিত করে। শূন্য/প্রস্তাবিত পদের তথ্য ছক-৩.২ শীটে আলাদাভাবে প্রদর্শিত হয়েছে।'
            : 'বিঃ দ্রঃ বর্তমান ডাটাবেস গ্রেড অনুযায়ী জনবল শ্রেণিবিন্যাস করা হয়েছে; তবে প্রদর্শিত অর্থ সংশোধিত/প্রাক্কলিত অর্থবছরের বাজেট হিসাব প্রতিফলিত করে। শূন্য/প্রস্তাবিত পদের তথ্য Vacant Posts 3.2 শীটে আলাদাভাবে প্রদর্শিত হয়েছে।',
        isBijoy,
        {
            size: 9,
            bold: true,
            italic: true,
            color: REF_BLACK,
            align: { horizontal: 'left', vertical: 'middle', wrapText: true },
        }
    );

    wsTopGrade.columns = [
        { width: 8 },  // A: SL
        { width: 28 }, // B: Description
        { width: 9 },  // C: Count
        ...Array.from({ length: 19 }, () => ({ width: 14 })), // D..V
    ];
    applyPageSetup(wsTopGrade, 6, 2);

    // =========================================================================
    // Sheet 3: Vacant Posts 3.2 (ছক-৩.২)
    // =========================================================================
    wsVacant.mergeCells('A1:O1');
    setStyledText(
        wsVacant.getCell('A1'),
        isBijoy
            ? `খুলনা কৃষি বিশ্ববিদ্যালয় — শূন্য / প্রস্তাবিত পদ (${fyBn} অর্থবছর) — ছক-৩.২`
            : `Khulna Agricultural University — Vacant / Proposed Posts FY ${fyCode} (ছক-৩.২)`,
        isBijoy,
        { size: 13, bold: true, align: { horizontal: 'center', vertical: 'middle' } }
    );
    wsVacant.getRow(1).height = 26;

    wsVacant.mergeCells('A2:O2');
    setStyledText(
        wsVacant.getCell('A2'),
        isBijoy
            ? 'ছক-০৩ এর বর্তমান জনবলের সারসংক্ষেপ থেকে সম্পূর্ণ আলাদা'
            : 'Kept strictly separate from Top Table 3 (ছক-০৩) existing staff summary',
        isBijoy,
        { size: 10, italic: true, color: REF_BLACK, align: { horizontal: 'center', vertical: 'middle' } }
    );
    wsVacant.getRow(2).height = 18;

    const vHeaderRow = wsVacant.addRow([
        lbl('SL', 'ক্রমিক'),
        lbl('Category', 'শ্রেণি'),
        lbl('Sub-Category', 'উপ-শ্রেণি'),
        lbl('Designation', 'পদবি'),
        lbl('Grade', 'গ্রেড'),
        lbl('Memo No', 'স্মারক নং'),
        lbl('Ad Date/Source', 'বিজ্ঞপ্তি সূত্র'),
        lbl('Expected Joining', 'সম্ভাব্য যোগদান'),
        lbl('Pay Scale', 'বেতন স্কেল'),
        lbl('Starting Basic', 'প্রারম্ভিক মূল বেতন'),
        lbl('Posts', 'পদ সংখ্যা'),
        lbl('Annual Basic', 'বার্ষিক মূল বেতন'),
        lbl('Special Benefit', 'বিশেষ সুবিধা'),
        lbl('Total Allowances', 'মোট ভাতা'),
        lbl('Grand Total', 'সর্বমোট'),
    ]);
    vHeaderRow.height = 36;
    applyRowBox(vHeaderRow, {
        fontName: headerFontName,
        fontSize: 9,
        bold: true,
        fillColor: REF_WHITE,
        fontColor: REF_BLACK,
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
        const grand = num(annualBasic + sb + allowSum);
        const nextRow = wsVacant.rowCount + 1;

        const row = wsVacant.addRow([
            idx + 1,
            translateCategory(p.category || '', isBijoy),
            translateSubCategory(p.sub_category || '', isBijoy),
            p.designation || '',
            num(p.grade_number),
            p.memo_no || '',
            p.ad_date_source || '',
            formatIsoDate(p.expected_joining_date),
            p.pay_scale_label || '',
            num(p.starting_basic),
            num(p.post_count),
            annualBasic,
            sb,
            allowSum,
            { formula: `L${nextRow}+M${nextRow}+N${nextRow}`, result: grand },
        ]);
        row.height = 19;
        applyRowBox(row, {
            fontName: ASCII_FONT,
            fontSize: 9,
            fillColor: REF_WHITE,
            fontColor: REF_BLACK,
            align: { vertical: 'middle', wrapText: true },
        });
        for (const colIdx of [2, 3, 4, 6, 7, 8, 9]) {
            const cell = row.getCell(colIdx);
            if (typeof cell.value === 'string' && cell.value !== '') {
                setStyledText(cell, cell.value, isBijoy, {
                    size: 9,
                    color: REF_BLACK,
                    fill: REF_WHITE,
                    align: { vertical: 'middle', wrapText: true, horizontal: colIdx === 8 ? 'center' : 'left' },
                    border: true,
                });
            }
        }
        row.getCell(10).numFmt = MONEY_FMT;
        for (let c = 12; c <= 15; c++) {
            row.getCell(c).font = { name: ASCII_FONT, size: 9, color: { argb: REF_BLACK } };
            row.getCell(c).numFmt = MONEY_FMT;
            row.getCell(c).alignment = { horizontal: 'right', vertical: 'middle' };
        }

        vPostSum += num(p.post_count);
        vBasicSum = num(vBasicSum + annualBasic);
        vSbSum = num(vSbSum + sb);
        vAllowSum = num(vAllowSum + allowSum);
        vGrandSum = num(vGrandSum + grand);
    });

    const vEnd = wsVacant.rowCount;
    const vTotalRow = wsVacant.addRow(['']);
    const vr = safeRow(vTotalRow.number);
    safeMerge(wsVacant, 'A', vr, 'J');
    vTotalRow.height = 22;
    applyRowBox(vTotalRow, {
        fontName: ASCII_FONT,
        fontSize: 10,
        bold: true,
        fillColor: REF_PEACH,
        fontColor: REF_BLACK,
        align: { horizontal: 'right', vertical: 'middle' },
        colCount: 15,
    });
    setStyledText(
        safeCell(wsVacant, 'A', vr),
        isBijoy ? 'মোট শূন্য / প্রস্তাবিত পদ' : 'TOTAL VACANT / PROPOSED POSTS',
        isBijoy,
        {
            size: 10,
            bold: true,
            color: REF_BLACK,
            fill: REF_PEACH,
            align: { horizontal: 'left', vertical: 'middle' },
            border: true,
        }
    );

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
    for (let c = 11; c <= 15; c++) {
        vTotalRow.getCell(c).font = { name: ASCII_FONT, size: 10, bold: true, color: { argb: REF_BLACK } };
        vTotalRow.getCell(c).alignment = { horizontal: 'right', vertical: 'middle' };
        if (c >= 12) vTotalRow.getCell(c).numFmt = MONEY_FMT;
    }

    wsVacant.columns = [
        { width: 8 }, { width: 16 }, { width: 20 }, { width: 24 }, { width: 9 },
        { width: 18 }, { width: 22 }, { width: 15 }, { width: 18 }, { width: 15 },
        { width: 10 }, { width: 18 }, { width: 18 }, { width: 18 }, { width: 18 },
    ];
    applyPageSetup(wsVacant, 3, 0);

    return wb;
}

/**
 * Generate and download a styled, print-ready multi-sheet FY Revised Budget workbook (.xlsx)
 * using lazy-loaded ExcelJS.
 *
 * @param {{ fiscalYear: Object, lines: Array, vacantPosts: Array }} payload
 * @param {{ mode?: 'unicode' | 'bijoy' }} options
 */
export async function exportBudgetWorkbook({ fiscalYear, lines = [], vacantPosts = [] }, { mode = 'unicode' } = {}) {
    const isBijoy = mode === 'bijoy';
    const fyCode = fiscalYear?.code || '2026-27';
    const wb = await buildBudgetWorkbook({ fiscalYear, lines, vacantPosts }, { mode });
    const buffer = await wb.xlsx.writeBuffer();
    const suffix = isBijoy ? 'Bijoy' : 'Unicode';
    triggerDownload(buffer, `KAU_Revised_Budget_FY_${fyCode}_${suffix}.xlsx`);
}
