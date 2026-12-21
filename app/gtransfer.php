<?php
declare(strict_types=1);

/**
 * 分组复制与迁移（2.8.2）。
 *
 * 【复制】把 A 组的内容整套复制成 B 组（可以是给自己，也可以是给另一个用户）。
 * 【迁移】把 A 组的内容整套搬到 B 组，然后清空 A 组。搬完 A 组要么删掉、要么留个空壳。
 *
 * 【为什么要成套搬运，而不是 UPDATE group_id】
 * 一个分组的内容不只在 entries 一张表里：
 *   entry_grams     全文检索的二字组索引（漏了 → 内容在、搜不到）
 *   entry_versions  历史版本（漏了 → 版本号从 v7 变成 v1，历史凭空消失）
 *   doc_links       文档与问答的关联（漏了 → 文档打开是空的）
 *   attachments     附件行（漏了 → 图片和文件名全丢）
 *   entry_videos    外链视频（2.8.2 新增）
 *   group_user      成员关系（迁移时要重算，不能照搬）
 * 少搬任何一张，用户看到的都是「数据丢了」，而不是「搬得不完整」。
 *
 * 【为什么复制用新 id、迁移也用新 id】
 * 复制必须用新 id（同一条内容在新组里是独立的一份，改一份不能影响另一份）。
 * 迁移本来可以只 UPDATE group_id，但那样 doc_links 里指向本组问答的关联
 * 仍然正确、指向**别组**问答的关联就错了——而后者在复制场景下必然出现。
 * 统一「新建行 + 重写关联」这一条路径，复制和迁移就不会有两套 bug。
 */

/**
 * 复制或迁移一个分组的全部内容。
 *
 * @param int    $srcId    源分组
 * @param string $mode     'copy' | 'move'
 * @param int    $ownerId  新分组的归属人（迁移时通常是接收方；0 = 共享分组）
 * @param string $newName  新分组名称（完整名称，调用方负责加昵称前缀）
 * @param string $newDesc  新分组说明
 * @param int    $byUser   操作人（写审计、记 created_by）
 *
 * 返回 ['ok'=>bool, 'group_id'=>新组 id, 'error'=>文案, 'stats'=>各项计数]
 *
 * 事务：整个搬运放在一个事务里。中途失败就整体回滚——
 * 半搬完的组比搬失败更糟：用户看到 300 条里少了 120 条，
 * 既没法判断少了哪些，也没法重试（重试会变成 180 + 300）。
 */
function group_transfer(int $srcId, string $mode, int $ownerId, string $newName, string $newDesc, int $byUser): array
{
    $src = group_by_id($srcId);
    if (!$src) {
        return ['ok' => false, 'group_id' => 0, 'error' => '源分组不存在', 'stats' => []];
    }
    if (!in_array($mode, ['copy', 'move'], true)) {
        return ['ok' => false, 'group_id' => 0, 'error' => 'mode 只能是 copy 或 move', 'stats' => []];
    }
    $newName = trim($newName);
    if ($newName === '') {
        return ['ok' => false, 'group_id' => 0, 'error' => '新分组名称不能为空', 'stats' => []];
    }

    // 同一归属人下不允许重名（否则后台列表里两个一模一样的名字，改东西会改错组）
    //
    // 坑：不能写 COALESCE(owner_id, 0) = ?。
    // SQLite 里 COALESCE 是表达式、不带列的整数亲和性，而 PDO 会把 int 参数绑成
    // 文本；integer 与 text 比较恒为假 → 重名检查形同不存在（本站踩过：能复制出
    // 两个同名组）。改成把 owner_id 的两条分支拆开写，比较的都是真列。
    if ($ownerId > 0) {
        $dup = one(
            'SELECT id FROM ' . tbl('groups') . ' WHERE name = ? AND owner_id = ?',
            [$newName, $ownerId]
        );
    } else {
        $dup = one(
            'SELECT id FROM ' . tbl('groups') . ' WHERE name = ? AND (owner_id IS NULL OR owner_id = 0)',
            [$newName]
        );
    }
    if ($dup) {
        return ['ok' => false, 'group_id' => 0, 'error' => '同名分组已存在：' . $newName, 'stats' => []];
    }

    $pdo = db();
    $pdo->beginTransaction();
    $stats = ['entries' => 0, 'versions' => 0, 'links' => 0, 'attachments' => 0, 'videos' => 0, 'grams' => 0];
    try {
        // 1) 建新组。slug 用新名字重生成，并避开已有 slug
        $newId = insert_row('groups', [
            'name'        => mb_substr($newName, 0, 120, 'UTF-8'),
            'slug'        => make_slug($newName),
            'description' => mb_substr($newDesc, 0, 480, 'UTF-8'),
            'owner_id'    => $ownerId,
            'sort'        => (int)($src['sort'] ?? 50),
            'created_at'  => now_str(),
        ]);

        // 2) 成员关系：归属人自动读写；共享分组（owner=0）要给操作人补一条，
        //    否则搬完之后操作人自己在前台看不见这个组（前台只认「自己的 + 被授权的」）
        if ($ownerId > 0) {
            insert_row('group_user', [
                'group_id' => $newId, 'user_id' => $ownerId,
                'can_read' => 1, 'can_write' => 1, 'created_at' => now_str(),
            ]);
        }
        if ($byUser > 0) {
            group_member_ensure($newId, $byUser, true);
        }

        // 3) 条目：先全部建出来，拿一张「旧 id → 新 id」映射，后面处理关联时要用
        $rows = all('SELECT * FROM ' . tbl('entries') . ' WHERE group_id = ? ORDER BY id', [$srcId]);
        $map = [];
        foreach ($rows as $r) {
            $oldId = (int)$r['id'];
            $nid = insert_row('entries', [
                'group_id'    => $newId,
                'kind'        => (string)$r['kind'],
                'title'       => $r['title'],
                'question'    => $r['question'],
                'body'        => $r['body'],
                'source'      => $r['source'],
                'source_date' => $r['source_date'],
                // 指纹照搬：qfp/afp 是「同问题/同答案」的判据，照搬才能继续幂等
                'qfp'         => $r['qfp'],
                'afp'         => $r['afp'],
                'version'     => (int)$r['version'],
                'status'      => (int)$r['status'],
                'created_by'  => $byUser > 0 ? $byUser : (int)($r['created_by'] ?? 0),
                'created_at'  => $r['created_at'],
                'updated_at'  => $r['updated_at'],
            ]);
            $map[$oldId] = $nid;
            $stats['entries']++;

            // 4) 检索索引：按新 id 重建。**不能**照搬旧 entry_id，
            //    否则新组的内容搜不到、旧组会搜出重复。顺手在这里做，
            //    省掉「再遍历一遍全部条目」的二次查找。
            reindex_entry($nid, (string)$r['title'], (string)$r['question'], (string)$r['body']);
            $stats['grams']++;
        }

        // 5) 历史版本
        foreach ($map as $oldId => $nid) {
            foreach (all('SELECT * FROM ' . tbl('entry_versions') . ' WHERE entry_id = ? ORDER BY id', [$oldId]) as $v) {
                insert_row('entry_versions', [
                    'entry_id'    => $nid,
                    'version'     => (int)$v['version'],
                    'title'       => $v['title'],
                    'question'    => $v['question'],
                    'body'        => $v['body'],
                    'source'      => $v['source'],
                    'source_date' => $v['source_date'],
                    'changed_by'  => $byUser > 0 ? $byUser : (int)($v['changed_by'] ?? 0),
                    'created_at'  => $v['created_at'],
                ]);
                $stats['versions']++;
            }
        }

        // 6) 文档关联。**只有两端都落在本次搬运范围内**的关联才保留：
        //    指向别组问答的关联如果照搬，新组里的文档就会链到别人组的内容，
        //    而那些内容新组的读者根本无权访问（点开是 403）。
        foreach ($map as $oldDocId => $newDocId) {
            $links = all('SELECT * FROM ' . tbl('doc_links') . ' WHERE doc_id = ? ORDER BY sort, id', [$oldDocId]);
            $i = 0;
            foreach ($links as $l) {
                $targetOld = (int)$l['entry_id'];
                if (!isset($map[$targetOld])) {
                    continue;
                }
                insert_row('doc_links', [
                    'doc_id'   => $newDocId,
                    'entry_id' => $map[$targetOld],
                    'sort'     => $i++,
                    'note'     => $l['note'],
                ]);
                $stats['links']++;
            }
        }

        // 7) 附件：**只搬行，不搬对象**。
        //    object_key 指向存储平台上的同一份字节，复制行是省事的做法（同一份
        //    文件被两个组引用）。代价是删附件时若只看单行就可能删掉别人还在用的
        //    对象——attachment_delete() 里已经有「同 object_key 是否被其他行引用」
        //    的判断，正是为这种共享场景写的。
        foreach ($map as $oldEntryId => $newEntryId) {
            foreach (all('SELECT * FROM ' . tbl('attachments') . ' WHERE entry_id = ? AND status = 1', [$oldEntryId]) as $a) {
                copy_attachment_row($a, $newId, $newEntryId, $byUser);
                $stats['attachments']++;
            }
        }
        // 没挂在条目上的（只属于分组的）附件
        foreach (all('SELECT * FROM ' . tbl('attachments') . ' WHERE group_id = ? AND entry_id IS NULL AND status = 1', [$srcId]) as $a) {
            copy_attachment_row($a, $newId, null, $byUser);
            $stats['attachments']++;
        }

        // 8) 外链视频
        foreach ($map as $oldEntryId => $newEntryId) {
            foreach (all('SELECT * FROM ' . tbl('entry_videos') . ' WHERE entry_id = ? ORDER BY sort, id', [$oldEntryId]) as $v) {
                insert_row('entry_videos', [
                    'entry_id'   => $newEntryId,
                    'group_id'   => $newId,
                    'url'        => $v['url'],
                    'provider'   => $v['provider'],
                    'video_id'   => $v['video_id'],
                    'title'      => $v['title'],
                    'sort'       => (int)$v['sort'],
                    'created_by' => $byUser > 0 ? $byUser : (int)($v['created_by'] ?? 0),
                    'created_at' => $v['created_at'],
                ]);
                $stats['videos']++;
            }
        }

        // 9) 迁移：清空源组。
        //    **不删组本身**，只把内容删干净并留个说明——分组 id 可能被
        //    API Key、成员关系、外部脚本引用着。把组删掉会让那些引用指向空气，
        //    而「组还在、但是空的」是每个人都能看懂的状态。
        if ($mode === 'move') {
            if (function_exists('vec_table_exists') && vec_table_exists()) {
                try {
                    q('DELETE FROM ' . tbl('entry_vectors') . ' WHERE entry_id IN (SELECT id FROM ' . tbl('entries') . ' WHERE group_id = ?)', [$srcId]);
                } catch (Throwable $e) {
                }
            }
            q('DELETE FROM ' . tbl('entry_grams') . ' WHERE entry_id IN (SELECT id FROM ' . tbl('entries') . ' WHERE group_id = ?)', [$srcId]);
            q('DELETE FROM ' . tbl('entry_versions') . ' WHERE entry_id IN (SELECT id FROM ' . tbl('entries') . ' WHERE group_id = ?)', [$srcId]);
            q('DELETE FROM ' . tbl('doc_links') . ' WHERE doc_id IN (SELECT id FROM ' . tbl('entries') . ' WHERE group_id = ?)', [$srcId]);
            q('DELETE FROM ' . tbl('entry_videos') . ' WHERE group_id = ?', [$srcId]);
            q('DELETE FROM ' . tbl('entries') . ' WHERE group_id = ?', [$srcId]);
            // 附件：源组里的行标记失效（对象可能被新组的行引用着，不能真删）
            q('UPDATE ' . tbl('attachments') . ' SET status = 0 WHERE group_id = ?', [$srcId]);
            update_row('groups', $srcId, [
                'description' => '内容已于 ' . date('Y-m-d') . ' 迁移到「' . $newName . '」',
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'group_id' => 0, 'error' => $e->getMessage(), 'stats' => $stats];
    }

    audit($mode === 'copy' ? 'group_copy' : 'group_move',
        'src=' . $srcId . ' dst=' . $newId . ' owner=' . $ownerId
        . ' entries=' . $stats['entries'] . ' att=' . $stats['attachments'] . ' videos=' . $stats['videos']);

    return ['ok' => true, 'group_id' => $newId, 'error' => '', 'stats' => $stats];
}

/**
 * 复制一条附件记录到新分组。
 *
 * 对象字节不复制，object_key 原样沿用；副本状态也一起复制，
 * 否则新组里的文件「行在、但没有可用副本」，下载会 404。
 */
function copy_attachment_row(array $a, int $newGroupId, ?int $newEntryId, int $byUser): int
{
    $nid = insert_row('attachments', [
        'group_id'   => $newGroupId,
        'entry_id'   => $newEntryId,
        'name'       => $a['name'],
        'ext'        => $a['ext'],
        'mime'       => $a['mime'],
        'size'       => (int)$a['size'],
        'sha256'     => $a['sha256'],
        'object_key' => (string)$a['object_key'],
        'created_by' => $byUser > 0 ? $byUser : (int)($a['created_by'] ?? 0),
        'created_at' => $a['created_at'],
        'status'     => 1,
    ]);
    foreach (all('SELECT * FROM ' . tbl('attachment_replicas') . ' WHERE attachment_id = ?', [(int)$a['id']]) as $r) {
        insert_row('attachment_replicas', [
            'attachment_id' => $nid,
            'provider_id'   => (int)$r['provider_id'],
            'object_key'    => (string)$r['object_key'],
            'state'         => (string)$r['state'],
            'size'          => (int)$r['size'],
            'synced_at'     => $r['synced_at'] ?? null,
            'last_error'    => $r['last_error'] ?? null,
        ]);
    }
    return $nid;
}