import fs from "node:fs/promises";
import { SpreadsheetFile, Workbook } from "@oai/artifact-tool";

const outputDir = "/Users/bey/Herd/github/picksports/outputs/gmail-mailmerge-template";
const workbook = Workbook.create();

const recipients = workbook.worksheets.add("Recipients");
const draft = workbook.worksheets.add("Draft Setup");
const validation = workbook.worksheets.add("Validation");

for (const sheet of [recipients, draft, validation]) {
  sheet.showGridLines = false;
}

const headers = [
  "Email Address",
  "First Name",
  "Last Name",
  "Company",
  "Role",
  "City",
  "Subject",
  "Greeting",
  "Personalized Line",
  "CTA Link",
  "Status",
  "Sent Date",
  "Notes",
  "Ready?",
];

const sampleRows = [
  [
    "jordan@example.com",
    "Jordan",
    "Lee",
    "Northstar Co.",
    "Founder",
    "Chicago",
    "=IF(OR($A2<>\"\",$B2<>\"\",$C2<>\"\",$D2<>\"\",$E2<>\"\",$F2<>\"\",$I2<>\"\",$J2<>\"\",$K2<>\"\",$L2<>\"\",$M2<>\"\"),IF('Draft Setup'!$B$3<>\"\",SUBSTITUTE(SUBSTITUTE(SUBSTITUTE('Draft Setup'!$B$3,\"{{First Name}}\",B2),\"{{Company}}\",D2),\"{{City}}\",F2),\"\"),\"\")",
    "=IF(OR($A2<>\"\",$B2<>\"\",$C2<>\"\",$D2<>\"\",$E2<>\"\",$F2<>\"\",$I2<>\"\",$J2<>\"\",$K2<>\"\",$L2<>\"\",$M2<>\"\"),IF(B2<>\"\",\"Hi \"&B2&\",\",\"Hi there,\"),\"\")",
    "Loved the recent launch at Northstar Co.",
    "https://example.com/demo",
    "Ready",
    "",
    "Sample row; replace before sending.",
    '=IF(OR($A2<>"",$B2<>"",$C2<>"",$D2<>"",$E2<>"",$F2<>"",$I2<>"",$J2<>"",$K2<>"",$L2<>"",$M2<>""),IF(AND(A2<>"",ISNUMBER(SEARCH("@",A2)),K2="Ready"),"Ready","Check"),"")',
  ],
  [
    "maya@example.com",
    "Maya",
    "Patel",
    "Brightline Studio",
    "Marketing Lead",
    "Austin",
    "=IF(OR($A3<>\"\",$B3<>\"\",$C3<>\"\",$D3<>\"\",$E3<>\"\",$F3<>\"\",$I3<>\"\",$J3<>\"\",$K3<>\"\",$L3<>\"\",$M3<>\"\"),IF('Draft Setup'!$B$3<>\"\",SUBSTITUTE(SUBSTITUTE(SUBSTITUTE('Draft Setup'!$B$3,\"{{First Name}}\",B3),\"{{Company}}\",D3),\"{{City}}\",F3),\"\"),\"\")",
    '=IF(OR($A3<>"",$B3<>"",$C3<>"",$D3<>"",$E3<>"",$F3<>"",$I3<>"",$J3<>"",$K3<>"",$L3<>"",$M3<>""),IF(B3<>"","Hi "&B3&",","Hi there,"),"")',
    "Your team's new case study stood out.",
    "https://example.com/demo",
    "Draft",
    "",
    "",
    '=IF(OR($A3<>"",$B3<>"",$C3<>"",$D3<>"",$E3<>"",$F3<>"",$I3<>"",$J3<>"",$K3<>"",$L3<>"",$M3<>""),IF(AND(A3<>"",ISNUMBER(SEARCH("@",A3)),K3="Ready"),"Ready","Check"),"")',
  ],
  [
    "",
    "",
    "",
    "",
    "",
    "",
    "=IF(OR($A4<>\"\",$B4<>\"\",$C4<>\"\",$D4<>\"\",$E4<>\"\",$F4<>\"\",$I4<>\"\",$J4<>\"\",$K4<>\"\",$L4<>\"\",$M4<>\"\"),IF('Draft Setup'!$B$3<>\"\",SUBSTITUTE(SUBSTITUTE(SUBSTITUTE('Draft Setup'!$B$3,\"{{First Name}}\",B4),\"{{Company}}\",D4),\"{{City}}\",F4),\"\"),\"\")",
    '=IF(OR($A4<>"",$B4<>"",$C4<>"",$D4<>"",$E4<>"",$F4<>"",$I4<>"",$J4<>"",$K4<>"",$L4<>"",$M4<>""),IF(B4<>"","Hi "&B4&",","Hi there,"),"")',
    "",
    "",
    "",
    "",
    "",
    '=IF(OR($A4<>"",$B4<>"",$C4<>"",$D4<>"",$E4<>"",$F4<>"",$I4<>"",$J4<>"",$K4<>"",$L4<>"",$M4<>""),IF(AND(A4<>"",ISNUMBER(SEARCH("@",A4)),K4="Ready"),"Ready","Check"),"")',
  ],
];

recipients.getRange("A1:N1").values = [headers];
recipients.getRange("A2:N4").values = sampleRows;
recipients.getRange("G2:G250").fillDown();
recipients.getRange("H2:H250").fillDown();
recipients.getRange("N2:N250").fillDown();

recipients.freezePanes.freezeRows(1);
recipients.getRange("A1:N1").format.fill.color = "#174A7C";
recipients.getRange("A1:N1").format.font.color = "#FFFFFF";
recipients.getRange("A1:N1").format.font.bold = true;
recipients.getRange("A1:N1").format.rowHeightPx = 32;
recipients.getRange("A1:N250").format.font.name = "Aptos";
recipients.getRange("A1:N250").format.font.size = 10;
recipients.getRange("A1:N250").format.borders = {
  insideHorizontal: { style: "thin", color: "#E6EAF0" },
  insideVertical: { style: "thin", color: "#EDF0F4" },
  bottom: { style: "thin", color: "#CBD5E1" },
};
recipients.getRange("A2:N250").format.fill.color = "#FFFFFF";
recipients.getRange("A2:N250").format.wrapText = true;
recipients.getRange("A:A").format.columnWidthPx = 190;
recipients.getRange("B:C").format.columnWidthPx = 115;
recipients.getRange("D:F").format.columnWidthPx = 150;
recipients.getRange("G:G").format.columnWidthPx = 250;
recipients.getRange("H:H").format.columnWidthPx = 130;
recipients.getRange("I:I").format.columnWidthPx = 260;
recipients.getRange("J:J").format.columnWidthPx = 220;
recipients.getRange("K:K").format.columnWidthPx = 105;
recipients.getRange("L:L").format.columnWidthPx = 110;
recipients.getRange("M:M").format.columnWidthPx = 230;
recipients.getRange("N:N").format.columnWidthPx = 85;
recipients.getRange("L2:L250").setNumberFormat("yyyy-mm-dd");
recipients.getRange("K2:K250").dataValidation = {
  rule: { type: "list", values: ["Draft", "Ready", "Sent", "Skip", "Bounced", "Replied"] },
};

recipients.getRange("N2:N250").conditionalFormats.add("containsText", {
  text: "Ready",
  format: { fill: { color: "#D9F99D" }, font: { color: "#365314", bold: true } },
});
recipients.getRange("N2:N250").conditionalFormats.add("containsText", {
  text: "Check",
  format: { fill: { color: "#FEE2E2" }, font: { color: "#991B1B", bold: true } },
});
recipients.getRange("K2:K250").conditionalFormats.add("containsText", {
  text: "Ready",
  format: { fill: { color: "#E0F2FE" }, font: { color: "#075985" } },
});
recipients.getRange("K2:K250").conditionalFormats.add("containsText", {
  text: "Sent",
  format: { fill: { color: "#DCFCE7" }, font: { color: "#166534" } },
});
recipients.getRange("K2:K250").conditionalFormats.add("containsText", {
  text: "Skip",
  format: { fill: { color: "#F3F4F6" }, font: { color: "#4B5563" } },
});

draft.getRange("A1:D1").merge();
draft.getRange("A1:D1").values = [["Gmail Mail Merge Draft Setup"]];
draft.getRange("A1:D1").format.fill.color = "#174A7C";
draft.getRange("A1:D1").format.font.color = "#FFFFFF";
draft.getRange("A1:D1").format.font.bold = true;
draft.getRange("A1:D1").format.font.size = 16;
draft.getRange("A1:D1").format.rowHeightPx = 36;

draft.getRange("A3:B8").values = [
  ["Default Subject", "Quick hello, {{First Name}}"],
  ["Available Placeholders", "{{First Name}}, {{Last Name}}, {{Company}}, {{Role}}, {{City}}, {{Greeting}}, {{Personalized Line}}, {{CTA Link}}"],
  ["Gmail Draft Name", "Mail Merge Outreach"],
  ["From Name", ""],
  ["Reply-To", ""],
  ["Unsubscribe Text", "Reply with unsubscribe and I will remove you."],
];
draft.getRange("A10:D10").merge();
draft.getRange("A10:D10").values = [["Email Body Template"]];
draft.getRange("A11:D11").merge();
draft.getRange("A11:D11").values = [[
  "{{Greeting}}\n\n{{Personalized Line}}\n\nI wanted to reach out because I think {{Company}} may be a strong fit for what we are sharing.\n\nYou can take a look here: {{CTA Link}}\n\nBest,\nYour Name\n\n{{Unsubscribe Text}}",
]];

draft.getRange("A3:A8").format.font.bold = true;
draft.getRange("A3:A8").format.fill.color = "#EAF2FA";
draft.getRange("A10:D10").format.fill.color = "#EAF2FA";
draft.getRange("A10:D10").format.font.bold = true;
draft.getRange("A1:D11").format.font.name = "Aptos";
draft.getRange("A1:D11").format.font.size = 10;
draft.getRange("A3:D11").format.borders = {
  insideHorizontal: { style: "thin", color: "#E6EAF0" },
  insideVertical: { style: "thin", color: "#EDF0F4" },
  top: { style: "thin", color: "#CBD5E1" },
  bottom: { style: "thin", color: "#CBD5E1" },
  left: { style: "thin", color: "#CBD5E1" },
  right: { style: "thin", color: "#CBD5E1" },
};
draft.getRange("A:A").format.columnWidthPx = 170;
draft.getRange("B:D").format.columnWidthPx = 220;
draft.getRange("A11:D11").format.wrapText = true;
draft.getRange("A11:D11").format.verticalAlignment = "top";
draft.getRange("A11:D11").format.rowHeightPx = 230;

validation.getRange("A1:D1").merge();
validation.getRange("A1:D1").values = [["Mail Merge Checks"]];
validation.getRange("A1:D1").format.fill.color = "#174A7C";
validation.getRange("A1:D1").format.font.color = "#FFFFFF";
validation.getRange("A1:D1").format.font.bold = true;
validation.getRange("A1:D1").format.font.size = 16;
validation.getRange("A3:B8").values = [
  ["Rows Marked Ready", '=COUNTIF(Recipients!K2:K250,"Ready")'],
  ["Rows Ready To Send", '=COUNTIF(Recipients!N2:N250,"Ready")'],
  ["Rows Needing Checks", '=COUNTIF(Recipients!N2:N250,"Check")'],
  ["Missing Emails in Started Rows", '=SUMPRODUCT(--(Recipients!A2:A250=""),--(((Recipients!B2:B250<>"")+(Recipients!C2:C250<>"")+(Recipients!D2:D250<>"")+(Recipients!E2:E250<>"")+(Recipients!F2:F250<>"")+(Recipients!I2:I250<>"")+(Recipients!J2:J250<>"")+(Recipients!K2:K250<>"")+(Recipients!L2:L250<>"")+(Recipients!M2:M250<>""))>0))'],
  ["Already Sent", '=COUNTIF(Recipients!K2:K250,"Sent")'],
  ["Skipped", '=COUNTIF(Recipients!K2:K250,"Skip")'],
];
validation.getRange("D3:D8").values = [["Allowed Statuses"], ["Draft"], ["Ready"], ["Sent"], ["Skip"], ["Bounced"]];
validation.getRange("D9").values = [["Replied"]];
validation.getRange("A10:D10").merge();
validation.getRange("A10:D10").values = [["Before running your merge, filter Recipients by Ready? = Ready and Status = Ready. Replace sample rows with your actual contacts."]];
validation.getRange("A3:A8").format.font.bold = true;
validation.getRange("A3:A8").format.fill.color = "#EAF2FA";
validation.getRange("B3:B8").setNumberFormat("#,##0");
validation.getRange("A10:D10").format.fill.color = "#FFF7ED";
validation.getRange("A10:D10").format.font.color = "#9A3412";
validation.getRange("A10:D10").format.wrapText = true;
validation.getRange("A1:D10").format.font.name = "Aptos";
validation.getRange("A1:D10").format.font.size = 10;
validation.getRange("A3:D10").format.borders = { preset: "all", style: "thin", color: "#E6EAF0" };
validation.getRange("A:A").format.columnWidthPx = 260;
validation.getRange("B:B").format.columnWidthPx = 110;
validation.getRange("D:D").format.columnWidthPx = 160;

await fs.mkdir(outputDir, { recursive: true });

const inspectRecipients = await workbook.inspect({
  kind: "table",
  sheetId: "Recipients",
  range: "A1:N8",
  include: "values,formulas",
  tableMaxRows: 8,
  tableMaxCols: 14,
  maxChars: 5000,
});
console.log(inspectRecipients.ndjson);

const errors = await workbook.inspect({
  kind: "match",
  searchTerm: "#REF!|#DIV/0!|#VALUE!|#NAME\\?|#N/A",
  options: { useRegex: true, maxResults: 300 },
  summary: "final formula error scan",
});
console.log(errors.ndjson);

for (const sheetName of ["Recipients", "Draft Setup", "Validation"]) {
  const preview = await workbook.render({ sheetName, autoCrop: "all", scale: 1, format: "png" });
  const bytes = new Uint8Array(await preview.arrayBuffer());
  await fs.writeFile(`${outputDir}/${sheetName.replaceAll(" ", "_").toLowerCase()}_preview.png`, bytes);
}

const output = await SpreadsheetFile.exportXlsx(workbook);
await output.save(`${outputDir}/gmail_mailmerge_template.xlsx`);
