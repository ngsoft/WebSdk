<?php

namespace Adminer;

add_driver('mongo', 'MongoDB alpha');

if (isset($_GET['mongo']))
{
    define('Adminer\DRIVER', 'mongo');

    if (class_exists('MongoDB\Driver\Manager'))
    {
        class Db extends SqlDb
        {
            public $extension   = 'MongoDB';
            public $server_info = MONGODB_VERSION;
            public $last_id;
            /** @var \MongoDB\Driver\Manager */ public $_link;
            public $_db;
            public $_db_name;

            public function attach(array $server, $username, $password)
            {
                $options     = [];

                if ('' != $username . $password)
                {
                    $options['username'] = $username;
                    $options['password'] = $password;
                }
                $db          = adminer()->database();

                if ('' != $db)
                {
                    $options['db'] = $db;
                }
                $auth_source = getenv('MONGO_AUTH_SOURCE');

                if ( ! $auth_source)
                {
                    // users are often allowed to authenticate only against the database they can access
                    $auth_source = key((array) $_SESSION['db'][DRIVER][SERVER][$username]);
                }

                if ('' != $auth_source)
                {
                    $options['authSource'] = $auth_source;
                }
                $this->_link = new \MongoDB\Driver\Manager('mongodb://' . url_host($server['host']) . ('' != $server['port'] ? ":{$server['port']}" : ''), $options);
                $result      = (
                    $options['username']
                    ? $this->executeDbCommand($options['db'] ?: 'admin', ['ping' => 1]) // the connection is authenticated before running the command
                    : $this->executeDbCommand('admin', ['listDatabases' => 1]) // ping doesn't require authentication so it would pass even on a server requiring it
                );
                return $result ? '' : $this->error;
            }

            public function executeCommand(array $command)
            {
                return $this->executeDbCommand($this->_db_name, $command);
            }

            public function executeDbCommand($db, array $command)
            {
                try
                {
                    return adminer()->executeQuery("{$db}.runCommand(" . json_encode($command) . ')', function () use ($db, $command)
                    {
                        return $this->_link->executeCommand($db, new \MongoDB\Driver\Command($command));
                    });
                } catch (\Exception $e)
                {
                    $this->error = $e->getMessage();
                    return [];
                }
            }

            public function executeBulkWrite($namespace, \MongoDB\Driver\BulkWrite $bulk, $counter)
            {
                try
                {
                    $results             = adminer()->executeQuery("{$namespace}.bulkWrite(" . $bulk->count() . ' operations)', function () use ($namespace, $bulk)
                    {
                        return $this->_link->executeBulkWrite($namespace, $bulk);
                    });
                    $this->affected_rows = $results->{$counter}();
                    return true;
                } catch (\Exception $e)
                {
                    $this->error = $e->getMessage();
                    return false;
                }
            }

            public function query($query, $unbuffered = false)
            {
                return false;
            }

            public function select_db($database)
            {
                $this->_db_name = $database;
                return true;
            }

            public function quote($string)
            {
                return json_encode($string, JSON_UNESCAPED_UNICODE);
            }
        }

        class Result
        {
            public $num_rows;
            private $rows   = [];
            private $offset = 0;
            private $types  = [];

            public function __construct($result)
            {
                foreach ($result as $item)
                {
                    $row          = [];

                    foreach ($item as $key => $val)
                    {
                        if (is_a($val, 'MongoDB\BSON\Binary'))
                        {
                            $this->types[$key] = 'blob'; // 'binary' is not recognized by is_blob()
                        }
                        $row[$key]
                            = (is_a($val, 'MongoDB\BSON\ObjectID') ? 'MongoDB\BSON\ObjectID("' . "{$val}\")"
                            : (is_a($val, 'MongoDB\BSON\UTCDatetime') ? $val->toDateTime()->format('Y-m-d H:i:s')
                            : (is_a($val, 'MongoDB\BSON\Binary') ? $val->getData() // ! allow downloading
                            : (is_a($val, 'MongoDB\BSON\Regex') ? "{$val}"
                            : (is_object($val) || is_array($val) ? json_encode($val, JSON_UNESCAPED_UNICODE)
                            : $val))))); // MongoMinKey, MongoMaxKey
                    }
                    $this->rows[] = $row;

                    foreach ($row as $key => $val)
                    {
                        if ( ! isset($this->rows[0][$key]))
                        {
                            $this->rows[0][$key] = null;
                        }
                    }
                }
                $this->num_rows = count($this->rows);
            }

            public function fetch_assoc()
            {
                $row    = current($this->rows);

                if ( ! $row)
                {
                    return $row;
                }
                $return = [];

                foreach ($this->rows[0] as $key => $val)
                {
                    $return[$key] = $row[$key];
                }
                next($this->rows);
                return $return;
            }

            public function fetch_row()
            {
                $return = $this->fetch_assoc();

                if ( ! $return)
                {
                    return $return;
                }
                return array_values($return);
            }

            public function fetch_field()
            {
                $keys = array_keys($this->rows[0]);
                $name = $keys[$this->offset++];
                return (object) [
                    'name'        => $name,
                    'native_type' => $this->types[$name],
                ];
            }
        }

        function get_databases($flush)
        {
            $return = [];

            foreach (connection()->executeCommand(['listDatabases' => 1]) as $dbs)
            {
                foreach ($dbs->databases as $db)
                {
                    $return[] = $db->name;
                }
            }
            return $return;
        }

        function count_tables(array $databases)
        {
            return [];
        }

        function tables_list()
        {
            $collections = [];

            foreach (connection()->executeCommand(['listCollections' => 1]) as $result)
            {
                $collections[$result->name] = 'table';
            }
            return $collections;
        }

        function drop_databases(array $databases)
        {
            return false;
        }

        function indexes($table, $connection2 = null)
        {
            $return = [];

            foreach (connection()->executeCommand(['listIndexes' => $table]) as $index)
            {
                $descs                = [];
                $columns              = [];

                foreach (get_object_vars($index->key) as $column => $type)
                {
                    $descs[]   = (-1 == $type ? '1' : null);
                    $columns[] = $column;
                }
                $return[$index->name] = [
                    'type'    => ('_id_' == $index->name ? 'PRIMARY' : (isset($index->unique) ? 'UNIQUE' : 'INDEX')),
                    'columns' => $columns,
                    'lengths' => [],
                    'descs'   => $descs,
                ];
            }
            return $return;
        }

        function fields($table)
        {
            $driver = driver();
            $fields = fields_from_edit();

            if ( ! $fields)
            {
                $result = $driver->select($table, ['*'], [], [], [], 10);

                if ($result)
                {
                    while ($row = $result->fetch_assoc())
                    {
                        foreach ($row as $key => $val)
                        {
                            $row[$key]    = null;
                            $fields[$key] = [
                                'field'          => $key,
                                'type'           => 'string',
                                'null'           => ($key != $driver->primary),
                                'auto_increment' => ($key == $driver->primary),
                                'privileges'     => [
                                    'insert' => 1,
                                    'select' => 1,
                                    'update' => 1,
                                    'where'  => 1,
                                    'order'  => 1,
                                ],
                            ];
                        }
                    }
                }
            }
            return $fields;
        }

        function found_rows(array $table_status, array $where)
        {
            $where   = where_to_query($where);
            $toArray = connection()->executeCommand(['count' => $table_status['Name'], 'query' => $where])->toArray();
            return $toArray[0]->n;
        }

        /** Convert the condition created by where() and selectSearchProcess() to a filter.
         * @param mixed $queryWhere
         *
         * @return null|mixed[] null if the condition is not understood
         */
        function sql_query_where_parser($queryWhere)
        {
            $queryWhere = preg_replace('~^\s*WHERE\s+~', '', $queryWhere);
            $offset     = 0;
            $return     = where_parse($queryWhere, $offset);
            return $offset == strlen($queryWhere) ? $return : null;
        }

        /** Parse conditions joined by AND or OR, the values are JSON strings which can contain the operators and parentheses.
         * @param mixed $query
         * @param mixed $offset
         *
         * @return null|mixed[]
         */
        function where_parse($query, &$offset)
        {
            $type  = '';
            $parts = [];

            while (true)
            {
                if ('(' == substr($query, $offset, 1))
                {
                    ++$offset;
                    $part = where_parse($query, $offset);

                    if (')' != substr($query, $offset, 1))
                    {
                        return null;
                    }
                    ++$offset;
                } else
                {
                    if ( ! preg_match('~(?:[^"()]|\(\w+\)|"(?:[^"\\\]|\\\.)*+")+?(?=\s+(?:AND|OR)\s|\)|\z)~A', $query, $match, 0, $offset)) // \(\w+\) - operators like (f)=
                    {return null;
                    }
                    $offset += strlen($match[0]);
                    $part = where_condition(trim($match[0]));
                }

                if (null === $part)
                {
                    return null;
                }
                $parts[] = $part;

                if ( ! preg_match('~\s+(AND|OR)\s+~A', $query, $match, 0, $offset))
                {
                    break;
                }

                if ($type && $type != $match[1]) // mixed AND and OR without parentheses
                {return null;
                }
                $type    = $match[1];
                $offset += strlen($match[0]);
            }
            return 1 == count($parts) ? $parts[0] : ['$' . strtolower($type) => $parts];
        }

        /** Get value from an expression created by Db::quote().
         * @param mixed[]|string $expression array from the json function
         *
         * @return null|mixed[]|string null for expressions which are not values, e.g. NULL
         */
        function unquote($expression)
        {
            if (is_array($expression))
            {
                return $expression;
            }
            $return = json_decode($expression, true);
            return json_last_error() ? null : $return;
        }

        /** @param list<string> $where conditions joined by AND, a condition which is not understood is ignored */
        function where_to_query(array $where = [])
        {
            $data = [];

            foreach ($where as $expression)
            {
                $condition = where_condition($expression);

                if (null !== $condition)
                {
                    $data['$and'][] = $condition;
                }
            }
            return $data;
        }

        /** Convert one condition "column operator value" to a filter.
         * @param mixed $expression
         *
         * @return null|mixed[] null if the condition is not understood
         */
        function where_condition($expression)
        {
            $operators              = implode('|', array_map('preg_quote', adminer()->operators()));

            if ( ! preg_match("~^(.+?) ({$operators}) (\"(?:[^\"\\\\]|\\\\.)*+\")\$~s", $expression, $match))
            {
                return null;
            }
            list(, $col, $op, $val) = $match;
            $val                    = unquote($val);

            if ( ! is_string($val))
            {
                return null;
            }

            if ('_id' == $col && preg_match('~^(MongoDB\\\BSON\\\ObjectID)\("(.+)"\)$~', $val, $match))
            {
                list(, $class, $val) = $match;
                $val                 = new $class($val);
            }

            if (preg_match('~^\(f\)(.+)~', $op, $match))
            {
                $val = (float) $val;
                $op  = $match[1];
            } elseif (preg_match('~^\(date\)(.+)~', $op, $match))
            {
                $dateTime = new \DateTime($val);
                $val      = new \MongoDB\BSON\UTCDatetime($dateTime->getTimestamp() * 1000);
                $op       = $match[1];
            }
            $ops                    = ['=' => '$eq', '!=' => '$ne', '>' => '$gt', '<' => '$lt', '>=' => '$gte', '<=' => '$lte', 'regex' => '$regex'];
            return isset($ops[$op]) ? [$col => [$ops[$op] => $val]] : null;
        }
    }

    class Driver extends SqlDriver
    {
        public static $extensions = ['MongoDB'];
        public static $jush       = 'mongo';

        public $insertFunctions   = ['json'];

        public $primary           = '_id';

        public function operators($tableStatus)
        {
            return [
                '=',
                '!=',
                '>',
                '<',
                '>=',
                '<=',
                'regex',
                '(f)=',
                '(f)!=',
                '(f)>',
                '(f)<',
                '(f)>=',
                '(f)<=',
                '(date)=',
                '(date)!=',
                '(date)>',
                '(date)<',
                '(date)>=',
                '(date)<=',
            ];
        }

        public static function connect($server, $username, $password)
        {
            if ('' == $server)
            {
                $server = 'localhost:27017';
            }
            return parent::connect($server, $username, $password);
        }

        public function select($table, array $select, array $where, array $group, array $order = [], $limit = 1, $page = 0, $print = false)
        {
            $select  = (
                $select == ['*']
                ? []
                : array_fill_keys($select, 1)
            );

            if (count($select) && ! isset($select['_id']))
            {
                $select['_id'] = 0;
            }
            $where   = where_to_query($where);
            $sort    = [];

            foreach ($order as $val)
            {
                $val        = preg_replace('~ DESC$~', '', $val, 1, $count);
                $sort[$val] = ($count ? -1 : 1);
            }
            $options = ['projection' => $select, 'sort' => $sort];

            if ($limit) // 0 - all rows, used by export
            {$limit               = min(200, $limit);
                $options['limit'] = $limit;
                $options['skip']  = $page * $limit;
            }

            try
            {
                $namespace = $this->conn->_db_name . ".{$table}";
                return new Result(adminer()->executeQuery("{$namespace}.find(" . json_encode($where) . ', ' . json_encode($options) . ')', function () use ($namespace, $where, $options)
                {
                    return $this->conn->_link->executeQuery($namespace, new \MongoDB\Driver\Query($where, $options));
                }));
            } catch (\Exception $e)
            {
                $this->conn->error = $e->getMessage();
                return false;
            }
        }

        public function update($table, array $set, $queryWhere, $limit = 0, $separator = "\n")
        {
            $db           = $this->conn->_db_name;
            $where        = sql_query_where_parser($queryWhere);

            if (null === $where) // ignoring a part of the condition would modify other documents
            {$this->conn->error = "Unsupported condition: {$queryWhere}";
                return false;
            }
            $bulk         = new \MongoDB\Driver\BulkWrite([]);

            if (isset($set['_id']))
            {
                unset($set['_id']);
            }
            $removeFields = [];

            foreach ($set as $key => $value)
            {
                $value = unquote($value);

                if (null === $value) // NULL and other expressions
                {$removeFields[$key] = 1;
                    unset($set[$key]);
                } else
                {
                    $set[$key] = $value;
                }
            }
            $update       = ['$set' => $set];

            if (count($removeFields))
            {
                $update['$unset'] = $removeFields;
            }
            $bulk->update($where, $update, ['upsert' => false]);
            return $this->conn->executeBulkWrite("{$db}.{$table}", $bulk, 'getModifiedCount');
        }

        public function delete($table, $queryWhere, $limit = 0)
        {
            $db    = $this->conn->_db_name;
            $where = sql_query_where_parser($queryWhere);

            if (null === $where)
            {
                $this->conn->error = "Unsupported condition: {$queryWhere}";
                return false;
            }
            $bulk  = new \MongoDB\Driver\BulkWrite([]);
            $bulk->delete($where, ['limit' => $limit]);
            return $this->conn->executeBulkWrite("{$db}.{$table}", $bulk, 'getDeletedCount');
        }

        public function insert($table, array $set)
        {
            $db   = $this->conn->_db_name;
            $bulk = new \MongoDB\Driver\BulkWrite([]);

            foreach ($set as $key => $value)
            {
                $value = unquote($value);

                if (null === $value) // NULL and other expressions
                {unset($set[$key]); // the field is not created at all
                } else
                {
                    $set[$key] = $value;
                }
            }

            if ('' == $set['_id'])
            {
                unset($set['_id']);
            }
            $bulk->insert($set);
            return $this->conn->executeBulkWrite("{$db}.{$table}", $bulk, 'getInsertedCount');
        }

        public function isSystem($db, $schema = '')
        {
            return in_array($db, ['admin', 'config', 'local']);
        }
    }

    function table($idf)
    {
        return $idf;
    }

    function idf_escape($idf)
    {
        return $idf;
    }

    function limit($query, $where, $limit, $offset = 0, $separator = ' ')
    {
        return " {$query}{$where}" . ($limit ? $separator . "LIMIT {$limit}" . ($offset ? " OFFSET {$offset}" : '') : '');
    }

    function limit1($table, $query, $where, $separator = "\n")
    {
        return limit($query, $where, 1, 0, $separator);
    }

    function table_status($name = '', $fast = false)
    {
        $return = [];

        foreach (('' != $name ? [$name => 1] : tables_list()) as $table => $type)
        {
            $return[$table] = ['Name' => $table, 'Engine' => ''];
        }
        return $return;
    }

    function create_database($db, $collation)
    {
        return true;
    }

    function rename_database($name, $collation)
    {
        return false;
    }

    function last_id($result)
    {
        return connection()->last_id;
    }

    function error()
    {
        return h(connection()->error);
    }

    function collations()
    {
        return [];
    }

    function logged_user()
    {
        $credentials = adminer()->credentials();
        return $credentials[1];
    }

    function alter_indexes($table, $alter)
    {
        foreach ($alter as $val)
        {
            list($type, $name, $set) = $val;

            if ('DROP' == $set)
            {
                $return = connection()->_db->command(['deleteIndexes' => $table, 'index' => $name]);
            } else
            {
                $columns = [];

                foreach ($set as $column)
                {
                    $column           = preg_replace('~ DESC$~', '', $column, 1, $count);
                    $columns[$column] = ($count ? -1 : 1);
                }
                $return  = connection()->_db->selectCollection($table)->ensureIndex($columns, [
                    'unique' => ('UNIQUE' == $type),
                    'name'   => $name,
                    // ! "sparse"
                ]);
            }

            if ($return['errmsg'])
            {
                connection()->error = $return['errmsg'];
                return false;
            }
        }
        return true;
    }

    function support($feature)
    {
        return preg_match('~database|indexes|descidx~', $feature);
    }

    function db_collation($db, array $collations) {}

    function information_schema($db) {}

    function is_view(array $table_status) {}

    function convert_field(array $field) {}

    function unconvert_field(array $field, $return)
    {
        return $return;
    }

    function foreign_keys($table)
    {
        return [];
    }

    function fk_support(array $table_status) {}

    function alter_table($table, $name, array $fields, array $foreign, $comment, $engine, $collation, $auto_increment, $partitioning)
    {
        if ('' == $table)
        {
            connection()->_db->createCollection($name);
            return true;
        }
    }

    function drop_tables(array $tables)
    {
        foreach ($tables as $table)
        {
            $response = connection()->_db->selectCollection($table)->drop();

            if ( ! $response['ok'])
            {
                return false;
            }
        }
        return true;
    }

    function truncate_tables(array $tables)
    {
        foreach ($tables as $table)
        {
            $response = connection()->_db->selectCollection($table)->remove();

            if ( ! $response['ok'])
            {
                return false;
            }
        }
        return true;
    }
}
