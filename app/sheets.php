<?php
declare(strict_types=1);

function sheet_by_entry(int $entryId): ?array { return one('SELECT * FROM ' . tbl('entry_sheets') . ' WHERE entry_id = ? LIMIT 1', [$entryId]); }
function sheet_cells(array $sheet): array { $x = json_decode((string)($sheet['cells'] ?? ''), true); return is_array($x) ? $x : []; }
function sheet_save(int $entryId, array $cells, int $rows = 20, int $cols = 10, string $name = 'Sheet1'): void {
    $data = ['entry_id'=>$entryId,'sheet_name'=>mb_substr($name,0,120,'UTF-8'),'row_count'=>max(1,min(500,$rows)),'col_count'=>max(1,min(100,$cols)),'cells'=>json_encode($cells,JSON_UNESCAPED_UNICODE),'updated_at'=>now_str()];
    $old = sheet_by_entry($entryId); if ($old) update_row('entry_sheets',(int)$old['id'],$data); else { $data['created_at']=now_str(); insert_row('entry_sheets',$data); }
}
function data_table_fields(int $entryId): array { return all('SELECT * FROM '.tbl('data_table_fields').' WHERE entry_id = ? ORDER BY sort,id',[$entryId]); }
function data_table_records(int $entryId): array { return all('SELECT * FROM '.tbl('data_table_records').' WHERE entry_id = ? ORDER BY sort,id',[$entryId]); }
function data_table_save(int $entryId, array $fields, array $records): void {
    q('DELETE FROM '.tbl('data_table_fields').' WHERE entry_id = ?',[$entryId]); q('DELETE FROM '.tbl('data_table_records').' WHERE entry_id = ?',[$entryId]);
    foreach ($fields as $i=>$f) insert_row('data_table_fields',['entry_id'=>$entryId,'field_name'=>mb_substr(trim((string)($f['name']??'未命名')),0,120,'UTF-8'),'field_type'=>in_array(($f['type']??'text'),['text','number','date','select','checkbox'],true)?$f['type']:'text','field_options'=>json_encode($f['options']??[],JSON_UNESCAPED_UNICODE),'sort'=>$i,'created_at'=>now_str()]);
    foreach ($records as $i=>$r) insert_row('data_table_records',['entry_id'=>$entryId,'record_data'=>json_encode(is_array($r)?$r:[],JSON_UNESCAPED_UNICODE),'sort'=>$i,'created_at'=>now_str(),'updated_at'=>now_str()]);
}
function data_table_record_data(array $r): array { $x=json_decode((string)($r['record_data']??''),true); return is_array($x)?$x:[]; }
