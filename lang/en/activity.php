<?php

return [
    'user.provisioner.quota' => '<b>:actor</b> changed the quota from :old_cpu CPU, :old_memory memory, :old_disk disk, server limit :old_servers to :new_cpu CPU, :new_memory memory, :new_disk disk, server limit :new_servers.',
    'user.provisioner.quota_added' => '<b>:actor</b> gave this account a quota of :new_cpu CPU, :new_memory memory, :new_disk disk, server limit :new_servers. It had no quota before.',
    'user.provisioner.quota_removed' => '<b>:actor</b> removed the quota override. It was :old_cpu CPU, :old_memory memory, :old_disk disk, server limit :old_servers. The account now uses :new_cpu CPU, :new_memory memory, :new_disk disk, server limit :new_servers.',
    'user.provisioner.quota_cleared' => '<b>:actor</b> removed the quota override. It was :old_cpu CPU, :old_memory memory, :old_disk disk, server limit :old_servers. The account has no quota now.',
    'user.provisioner.quota_access' => '<b>:actor</b> changed which eggs and nodes the quota allows. Eggs: :eggs. Nodes: :nodes.',
    'user.provisioner.quota_ban' => '<b>:actor</b> blocked this account from creating, resizing, and deleting servers.',
    'user.provisioner.quota_unban' => '<b>:actor</b> allowed this account to use its quota again.',
    'server.provisioner.create' => 'Created the server with <b>:cpu</b> CPU, <b>:memory</b> memory, and <b>:disk</b> disk',
    'server.provisioner.resources' => 'Changed the resources from <b>:old_cpu</b> CPU, <b>:old_memory</b> memory, and <b>:old_disk</b> disk to <b>:new_cpu</b> CPU, <b>:new_memory</b> memory, and <b>:new_disk</b> disk',
    'server.provisioner.delete' => 'Deleted the server <b>:name</b>',
];
