import * as XLSX from 'xlsx';

const CATEGORY_ORDER = [
    { category: 'Teacher', labelBn: 'শিক্ষক', subCategories: ['Professor', 'Associate Professor', 'Assistant Professor', 'Lecturer'] },
    { category: 'Officer', labelBn: 'কর্মকর্তা', subCategories: ['Grade 1-9', 'Grade 10'] },
    { category: 'Class 3', labelBn: '৩য় শ্রেণি (গ্রেড ১১-১৬)', subCategories: ['Grade 11-16'] },
    { category: 'Class 4', labelBn: '৪র্থ শ্রেণি (গ্রেড ১৭-২০)', subCategories: ['Grade 17-20'] },
];

const ALLOWANCE_FIELDS = [
    { key: 'charge_allowance', col: 'Q', label: 'Charge Allowance / দায়িত্ব ভাতা' },
    { key: 'conveyance_allowance', col: 'R', label: 'Conveyance / যাতায়াত ভাতা' },
    { key: 'education_allowance', col: 'S', label: 'Education / শিক্ষা সহায়ক ভাতা' },
    { key: 'hill_allowance', col: 'T', label: 'Hill / পাহাড়ি ভাতা' },
    { key: 'house_rent_allowance', col: 'U', label: 'House Rent / বাড়ি ভাড়া ভাতা' },
    { key: 'medical_allowance', col: 'V', label: 'Medical / চিকিৎসা ভাতা' },
    { key: 'mobile_allowance', col: 'W', label: 'Mobile / মোবাইল ভাতা' },
    { key: 'telephone_allowance', col: 'X', label: 'Telephone / টেলিফোন ভাতা' },
    { key: 'tiffin_allowance', col: 'Y', label: 'Tiffin / টিফিন ভাতা' },
    { key: 'washing_allowance', col: 'Z', label: 'Washing / ধোলাই ভাতা' },
    { key: 'intern_allowance', col: 'AA', label: 'Intern / ইন্টার্ন ভাতা' },
    { key: 'festival_bonus', col: 'AB', label: 'Festival Bonus / উৎসব ভাতা' },
    { key: 'recreation_allowance', col: 'AC', label: 'Recreation / শ্রান্তি বিনোদন ভাতা' },
    { key: 'bangla_new_year_allowance', col: 'AD', label: 'Bangla New Year / বাংলা নববর্ষ ভাতা' },
    { key: 'others_allowance', col: 'AE', label: 'Others Allowance / অন্যান্য ভাতা' },
];

function num(v) {
    const n = Number(v || 0);
    return Number.isFinite(n) ? Math.round(n * 100) / 100 : 0;
}

function setFormula(ws, ref, formula, cachedValue = 0) {
    ws[ref] = { t: 'n', f: formula, v: num(cachedValue), z: '#,##0.00' };
}

function setMoney(ws, ref, value) {
    ws[ref] = { t: 'n', v: num(value), z: '#,##0.00' };
}

/**
 * Generate and download an editable multi-sheet FY 2026-27 Revised Budget workbook (.xlsx).
 * - Sheet 1: Top Table 3 (ছক-০৩) — existing staff only, formulas referencing Sheet 2 subtotals
 * - Sheet 2: Detail Table 3.1 (ছক-৩.১) — Cols A-AG with real Excel formulas for AF, AG & subtotals
 * - Sheet 3: Vacant Posts 3.2 (ছক-৩.২) — separate sheet for vacant/proposed posts
 */
export function exportBudgetWorkbook({ fiscalYear, lines = [], vacantPosts = [] }) {
    const wb = XLSX.utils.book_new();
    const fyCode = fiscalYear?.code || '2026-27';

    // -------------------------------------------------------------------------
    // Sheet 2: Detail Table 3.1 (ছক-৩.১) — build first to record subtotal row #s
    // -------------------------------------------------------------------------
    const detailHeaders = [
        'SL / ক্রমিক',
        'Employee Code / আইডি',
        'Name / নাম',
        'Designation / পদবি',
        'Department / বিভাগ-দপ্তর',
        'Category / শ্রেণি',
        'Grade / গ্রেড',
        'Job Status / চাকরির অবস্থা',
        'Present Post Joining / বর্তমান পদে যোগদান',
        'Appointment Type / নিয়োগের ধরন',
        'Promotions / পদোন্নতি',
        'Upgradations / আপগ্রেডেশন',
        'DOB / জন্ম তারিখ',
        'Religion / ধর্ম',
        'Annual Basic Pay / বার্ষিক মূল বেতন (O)',
        'Special Benefit / বিশেষ সুবিধা (P)',
        ...ALLOWANCE_FIELDS.map((f) => `${f.label} (${f.col})`),
        'Total Allowances / মোট ভাতা (AF)',
        'Grand Total / সর্বমোট (AG)',
    ];

    const detailRows = [
        [`Khulna Agricultural University — Revised Budget Detail FY ${fyCode} (ছক-৩.১)`],
        [`Fiscal Year: ${fiscalYear?.start_date || '2026-07-01'} to ${fiscalYear?.end_date || '2027-06-30'} | Existing Active Staff Only`],
        detailHeaders,
    ];

    const wsDetail = XLSX.utils.aoa_to_sheet(detailRows);
    let r = 4; // 1-based Excel row index for first data/section row
    const subTotalRefs = {}; // key: `${cat}::${sub}` => { row, count, basic, sb, allowances, grand }
    const catSubtotalRows = {}; // key: cat => { row, subRows: [] }
    let sl = 1;

    const sumCols = ['O', 'P', ...ALLOWANCE_FIELDS.map((f) => f.col), 'AF', 'AG'];

    for (const grp of CATEGORY_ORDER) {
        const subRowNumbers = [];
        let catBasic = 0;
        let catSb = 0;
        let catAllow = 0;
        let catGrand = 0;
        let catCount = 0;

        for (const sub of grp.subCategories) {
            const members = lines.filter(
                (l) => l.category_bucket === grp.category && l.sub_category_bucket === sub
            );

            // Section header row
            XLSX.utils.sheet_add_aoa(
                wsDetail,
                [[`${grp.category} (${grp.labelBn}) — ${sub}`]],
                { origin: `A${r}` }
            );
            r++;

            const startDataRow = r;
            let sBasic = 0;
            let sSb = 0;
            let sAllow = 0;
            let sGrand = 0;

            for (const m of members) {
                const basic = num(m.annual_basic_total);
                const sb = num(m.special_benefit_total);
                const allowSum = ALLOWANCE_FIELDS.reduce((acc, f) => acc + num(m[f.key]), 0);
                const grand = basic + sb + allowSum;

                XLSX.utils.sheet_add_aoa(
                    wsDetail,
                    [[
                        sl++,
                        m.employee_code || '',
                        m.employee_name || '',
                        m.designation_name || '',
                        m.department_name || '',
                        `${grp.category} - ${sub}`,
                        m.grade_name || '',
                        m.job_status || '',
                        m.present_post_joining_date || m.joining_date || '',
                        m.appointment_type || '',
                        num(m.promotion_count),
                        num(m.upgradation_count),
                        m.date_of_birth || '',
                        m.religion || '',
                    ]],
                    { origin: `A${r}` }
                );

                setMoney(wsDetail, `O${r}`, basic);
                setMoney(wsDetail, `P${r}`, sb);
                for (const f of ALLOWANCE_FIELDS) {
                    setMoney(wsDetail, `${f.col}${r}`, m[f.key]);
                }
                setFormula(wsDetail, `AF${r}`, `SUM(Q${r}:AE${r})`, allowSum);
                setFormula(wsDetail, `AG${r}`, `O${r}+P${r}+AF${r}`, grand);

                sBasic += basic;
                sSb += sb;
                sAllow += allowSum;
                sGrand += grand;
                r++;
            }

            const endDataRow = r - 1;
            const subTotalRow = r;
            XLSX.utils.sheet_add_aoa(
                wsDetail,
                [[`Subtotal: ${grp.category} — ${sub} (${members.length} staff)`]],
                { origin: `A${subTotalRow}` }
            );

            for (const col of sumCols) {
                const cached = col === 'O' ? sBasic
                    : col === 'P' ? sSb
                    : col === 'AF' ? sAllow
                    : col === 'AG' ? sGrand
                    : members.reduce((acc, m) => {
                        const field = ALLOWANCE_FIELDS.find((f) => f.col === col);
                        return acc + (field ? num(m[field.key]) : 0);
                    }, 0);

                if (endDataRow >= startDataRow) {
                    setFormula(wsDetail, `${col}${subTotalRow}`, `SUM(${col}${startDataRow}:${col}${endDataRow})`, cached);
                } else {
                    setMoney(wsDetail, `${col}${subTotalRow}`, 0);
                }
            }

            subTotalRefs[`${grp.category}::${sub}`] = {
                row: subTotalRow,
                count: members.length,
                basic: sBasic,
                sb: sSb,
                allowances: sAllow,
                grand: sGrand,
            };
            subRowNumbers.push(subTotalRow);
            catCount += members.length;
            catBasic += sBasic;
            catSb += sSb;
            catAllow += sAllow;
            catGrand += sGrand;
            r++;
        }

        const catTotalRow = r;
        XLSX.utils.sheet_add_aoa(
            wsDetail,
            [[`TOTAL ${grp.category} (${grp.labelBn}) — ${catCount} staff`]],
            { origin: `A${catTotalRow}` }
        );
        for (const col of sumCols) {
            const expr = subRowNumbers.map((rn) => `${col}${rn}`).join('+');
            const cached = col === 'O' ? catBasic
                : col === 'P' ? catSb
                : col === 'AF' ? catAllow
                : col === 'AG' ? catGrand
                : 0;
            setFormula(wsDetail, `${col}${catTotalRow}`, expr || '0', cached);
        }
        catSubtotalRows[grp.category] = { row: catTotalRow, count: catCount, basic: catBasic, sb: catSb, allowances: catAllow, grand: catGrand };
        r += 2;
    }

    const detailGrandRow = r;
    const allCatRows = CATEGORY_ORDER.map((g) => catSubtotalRows[g.category].row);
    const totalStaffCount = lines.length;
    const totalBasicAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].basic, 0);
    const totalSbAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].sb, 0);
    const totalAllowAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].allowances, 0);
    const totalGrandAll = CATEGORY_ORDER.reduce((a, g) => a + catSubtotalRows[g.category].grand, 0);

    XLSX.utils.sheet_add_aoa(
        wsDetail,
        [[`GRAND TOTAL EXISTING STAFF (${totalStaffCount})`]],
        { origin: `A${detailGrandRow}` }
    );
    for (const col of sumCols) {
        const expr = allCatRows.map((rn) => `${col}${rn}`).join('+');
        const cached = col === 'O' ? totalBasicAll
            : col === 'P' ? totalSbAll
            : col === 'AF' ? totalAllowAll
            : col === 'AG' ? totalGrandAll
            : 0;
        setFormula(wsDetail, `${col}${detailGrandRow}`, expr, cached);
    }

    wsDetail['!ref'] = `A1:AG${detailGrandRow}`;
    wsDetail['!cols'] = detailHeaders.map((_, i) => ({ wch: i === 2 ? 26 : i >= 14 ? 16 : 14 }));

    // -------------------------------------------------------------------------
    // Sheet 1: Top Table 3 (ছক-০৩) — existing staff only, referencing Sheet 2
    // -------------------------------------------------------------------------
    const wsTop = XLSX.utils.aoa_to_sheet([
        [`Khulna Agricultural University — Budget Top Table FY ${fyCode} (ছক-০৩)`],
        ['Existing Active Staff Summary Only (Vacant/Proposed Posts are on Sheet 3: Vacant Posts 3.2)'],
        [
            'Category / শ্রেণি',
            'Sub-Category / উপ-শ্রেণি',
            'Staff Count / জনবল',
            'Annual Basic / বার্ষিক মূল বেতন',
            'Special Benefit / বিশেষ সুবিধা',
            'Total Allowances / মোট ভাতা',
            'Grand Total / সর্বমোট',
        ],
    ]);

    let tr = 4;
    const topCatTotalRows = [];
    for (const grp of CATEGORY_ORDER) {
        const startSub = tr;
        let grpCount = 0;
        let grpBasic = 0;
        let grpSb = 0;
        let grpAllow = 0;
        let grpGrand = 0;

        for (const sub of grp.subCategories) {
            const ref = subTotalRefs[`${grp.category}::${sub}`];
            XLSX.utils.sheet_add_aoa(
                wsTop,
                [[`${grp.category} (${grp.labelBn})`, sub, ref.count]],
                { origin: `A${tr}` }
            );
            setFormula(wsTop, `D${tr}`, `'Detail Table 3.1'!O${ref.row}`, ref.basic);
            setFormula(wsTop, `E${tr}`, `'Detail Table 3.1'!P${ref.row}`, ref.sb);
            setFormula(wsTop, `F${tr}`, `'Detail Table 3.1'!AF${ref.row}`, ref.allowances);
            setFormula(wsTop, `G${tr}`, `D${tr}+E${tr}+F${tr}`, ref.grand);

            grpCount += ref.count;
            grpBasic += ref.basic;
            grpSb += ref.sb;
            grpAllow += ref.allowances;
            grpGrand += ref.grand;
            tr++;
        }

        const endSub = tr - 1;
        XLSX.utils.sheet_add_aoa(
            wsTop,
            [[`Subtotal: ${grp.category}`, grp.labelBn]],
            { origin: `A${tr}` }
        );
        wsTop[`C${tr}`] = { t: 'n', f: `SUM(C${startSub}:C${endSub})`, v: grpCount };
        setFormula(wsTop, `D${tr}`, `SUM(D${startSub}:D${endSub})`, grpBasic);
        setFormula(wsTop, `E${tr}`, `SUM(E${startSub}:E${endSub})`, grpSb);
        setFormula(wsTop, `F${tr}`, `SUM(F${startSub}:F${endSub})`, grpAllow);
        setFormula(wsTop, `G${tr}`, `SUM(G${startSub}:G${endSub})`, grpGrand);
        topCatTotalRows.push(tr);
        tr++;
    }

    XLSX.utils.sheet_add_aoa(wsTop, [['GRAND TOTAL / সর্বমোট (Existing Staff Only)', '']], { origin: `A${tr}` });
    wsTop[`C${tr}`] = { t: 'n', f: topCatTotalRows.map((rn) => `C${rn}`).join('+'), v: totalStaffCount };
    setFormula(wsTop, `D${tr}`, topCatTotalRows.map((rn) => `D${rn}`).join('+'), totalBasicAll);
    setFormula(wsTop, `E${tr}`, topCatTotalRows.map((rn) => `E${rn}`).join('+'), totalSbAll);
    setFormula(wsTop, `F${tr}`, topCatTotalRows.map((rn) => `F${rn}`).join('+'), totalAllowAll);
    setFormula(wsTop, `G${tr}`, topCatTotalRows.map((rn) => `G${rn}`).join('+'), totalGrandAll);

    wsTop['!ref'] = `A1:G${tr}`;
    wsTop['!cols'] = [{ wch: 28 }, { wch: 22 }, { wch: 16 }, { wch: 20 }, { wch: 20 }, { wch: 20 }, { wch: 22 }];

    // -------------------------------------------------------------------------
    // Sheet 3: Vacant Posts 3.2 (ছক-৩.২)
    // -------------------------------------------------------------------------
    const wsVacant = XLSX.utils.aoa_to_sheet([
        [`Khulna Agricultural University — Vacant / Proposed Posts FY ${fyCode} (ছক-৩.২)`],
        ['Kept strictly separate from Top Table 3 (ছক-০৩) existing staff summary'],
        [
            'SL / ক্রমিক',
            'Category / শ্রেণি',
            'Sub-Category / উপ-শ্রেণি',
            'Designation / পদবি',
            'Grade / গ্রেড',
            'Memo No / স্মারক নং',
            'Ad Date/Source / বিজ্ঞপ্তি সূত্র',
            'Expected Joining / সম্ভাব্য যোগদান',
            'Pay Scale / বেতন স্কেল',
            'Starting Basic / প্রারম্ভিক মূল বেতন',
            'Post Count / পদ সংখ্যা',
            'Annual Basic / বার্ষিক মূল বেতন',
            'Special Benefit / বিশেষ সুবিধা',
            'Total Allowances / মোট ভাতা',
            'Grand Total / সর্বমোট',
        ],
    ]);

    let vr = 4;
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

        XLSX.utils.sheet_add_aoa(
            wsVacant,
            [[
                idx + 1,
                p.category || '',
                p.sub_category || '',
                p.designation || '',
                num(p.grade_number),
                p.memo_no || '',
                p.ad_date_source || '',
                p.expected_joining_date || '',
                p.pay_scale_label || '',
                num(p.starting_basic),
                num(p.post_count),
            ]],
            { origin: `A${vr}` }
        );
        setMoney(wsVacant, `L${vr}`, annualBasic);
        setMoney(wsVacant, `M${vr}`, sb);
        setMoney(wsVacant, `N${vr}`, allowSum);
        setFormula(wsVacant, `O${vr}`, `L${vr}+M${vr}+N${vr}`, grand);

        vPostSum += num(p.post_count);
        vBasicSum += annualBasic;
        vSbSum += sb;
        vAllowSum += allowSum;
        vGrandSum += grand;
        vr++;
    });

    const vEnd = vr - 1;
    XLSX.utils.sheet_add_aoa(wsVacant, [['TOTAL VACANT / PROPOSED POSTS']], { origin: `A${vr}` });
    if (vEnd >= 4) {
        wsVacant[`K${vr}`] = { t: 'n', f: `SUM(K4:K${vEnd})`, v: vPostSum };
        setFormula(wsVacant, `L${vr}`, `SUM(L4:L${vEnd})`, vBasicSum);
        setFormula(wsVacant, `M${vr}`, `SUM(M4:M${vEnd})`, vSbSum);
        setFormula(wsVacant, `N${vr}`, `SUM(N4:N${vEnd})`, vAllowSum);
        setFormula(wsVacant, `O${vr}`, `SUM(O4:O${vEnd})`, vGrandSum);
    } else {
        setMoney(wsVacant, `L${vr}`, 0);
        setMoney(wsVacant, `M${vr}`, 0);
        setMoney(wsVacant, `N${vr}`, 0);
        setMoney(wsVacant, `O${vr}`, 0);
    }
    wsVacant['!ref'] = `A1:O${vr}`;
    wsVacant['!cols'] = [
        { wch: 10 }, { wch: 14 }, { wch: 18 }, { wch: 24 }, { wch: 10 },
        { wch: 18 }, { wch: 22 }, { wch: 16 }, { wch: 18 }, { wch: 16 },
        { wch: 12 }, { wch: 18 }, { wch: 18 }, { wch: 18 }, { wch: 18 },
    ];

    XLSX.utils.book_append_sheet(wb, wsTop, 'Top Table 3');
    XLSX.utils.book_append_sheet(wb, wsDetail, 'Detail Table 3.1');
    XLSX.utils.book_append_sheet(wb, wsVacant, 'Vacant Posts 3.2');

    XLSX.writeFile(wb, `KAU_Revised_Budget_FY_${fyCode}.xlsx`);
}
